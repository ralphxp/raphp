# Cookies

`Raphp\Http\Cookies` reads cookies from a request and sets them on a response, with safe defaults. A cookie can be
plain, signed (the browser can read it but not change it) or sealed (the browser can neither read nor change it).

## A signed counter

This server counts a visitor's visits in a signed cookie. Save it as `apps/visits/main.php`:

```php
<?php

declare(strict_types=1);

use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Core\Kernel;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Http\Cookies;
use Raphp\Http\HttpServer;

require __DIR__ . '/../../vendor/autoload.php';

$logger = (new LoggerFactory())->create(LogLevel::Warning);
$key = sodium_base642bin((string) getenv('APP_KEY'), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
$cookies = new Cookies([$key]);

$server = new HttpServer($logger);
$server->route('GET', '/visit', static function (Request $request) use ($cookies): Response {
    $visits = (int) ($cookies->getSigned($request, 'visits') ?? 0) + 1;
    $response = new Response(200, ['content-type' => 'text/plain'], "visit number {$visits}\n");
    $cookies->setSigned($request, $response, 'visits', (string) $visits, maxAge: 3600);

    return $response;
});
$server->expose('127.0.0.1:8080');

$kernel = new Kernel($logger);
$server->attach($kernel);
exit($kernel->run(static function (Kernel $kernel) use ($server): void {
    $server->start();
    $kernel->awaitStop();
}));
```

Make a key once and keep it with your other secrets (see [Keys](#keys)), then run it:

```sh
export APP_KEY=$(php -r 'require "vendor/autoload.php"; echo sodium_bin2base64(Raphp\Crypto\Crypto::newKey(), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING), "\n";')
php apps/visits/main.php
```

With `curl -b jar -c jar http://127.0.0.1:8080/visit` three times, the answers are `visit number 1`, `2`, `3`, and
the response carries:

```text
set-cookie: visits=s1.AAAAAGsQcPM0.wPQx2CqC-rV00Tl0p1N2mGWQGYOBR1wQHJZ_T9Z9ba4; Max-Age=3600; Path=/; HttpOnly; SameSite=Lax
```

A visitor who edits the cookie gets `visit number 1` again: `getSigned()` returns null for a value it did not sign.

## The three kinds

| Kind   | Write          | Read           | The browser can                     | Needs a key |
|--------|----------------|----------------|-------------------------------------|-------------|
| plain  | `set()`        | `get()`        | read and change it                  | no          |
| signed | `setSigned()`  | `getSigned()`  | read it; a change is refused        | yes         |
| sealed | `setSealed()`  | `getSealed()`  | nothing: it is encrypted            | yes         |

All the readers return the value as a string, or null when the request has no such cookie. `getSigned()` and
`getSealed()` also return null when the value was changed, made with a key you no longer list, copied from a cookie
of another name, or has expired. Treat null as "no cookie" and start afresh.

### Plain cookies

```php
$cookies = new Cookies();   // no key needed for plain cookies
$cookies->set($request, $response, 'theme', 'dark', maxAge: 365 * 86400);
$theme = $cookies->get($request, 'theme') ?? 'light';
```

The value can be any text: it is URL-encoded on the way out and decoded on the way in, so `;`, spaces or emoji cannot
break the header. Never trust a plain cookie: the visitor can set it to anything.

### Sealed cookies

Use a sealed cookie when the visitor must not see the value. This cart keeps a JSON list:

```php
$server->route('GET', '/add/{item}', static function (Request $request) use ($cookies): Response {
    $cart = json_decode($cookies->getSealed($request, 'cart') ?? '[]', true);
    $cart[] = Router::parameters($request)['item'];
    $response = new Response(200, ['content-type' => 'text/plain'], implode(', ', $cart) . "\n");
    $cookies->setSealed($request, $response, 'cart', json_encode($cart), maxAge: 86400);

    return $response;
});
```

Two visits to `/add/apple` and `/add/pear` answer `apple`, then `apple, pear`; the cookie is
`cart=e1.AcADe75-lP1N...` and shows nothing of its contents.

## Forgetting a cookie

```php
$cookies->forget($request, $response, 'cart');
```

This sends an empty value that expired in 1970, which makes the browser delete the cookie at once:

```text
set-cookie: cart=; Expires=Thu, 1 Jan 1970 0:00:00 GMT; Path=/; HttpOnly; SameSite=Lax
```

It works for every kind. Use the same `Cookies` options (path and domain) that set the cookie, or the browser keeps it.

## How long a cookie lives

`maxAge` is in seconds. Without it, the cookie ends when the browser session ends. `maxAge: 0` deletes it, like
`forget()`.

A signed or sealed cookie also carries its expiry inside the signed value, and the server checks it. A browser (or
anyone who copied the cookie) that keeps it past `maxAge` gets null from `getSigned()`/`getSealed()`. A cookie set
without `maxAge` has no expiry of its own here.

## Keys

```php
use Raphp\Crypto\Crypto;

$key = Crypto::newKey();   // 32 random bytes; do this once, not on every start
echo sodium_bin2base64($key, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING), "\n";
```

Store the printed text as a secret, for example in an environment variable, and decode it when the application
starts, as the first sample does. A key of the wrong length throws `InvalidArgumentException` ("a cookie key is 32
bytes long"). Calling `setSigned()` or `setSealed()` on a `Cookies` made without keys throws too.

`Cookies` derives its own signing and sealing keys from yours, so the same key can serve other purposes elsewhere
([one key per purpose](crypto.md#one-key-per-purpose)). Still, a key of its own for cookies is simplest.

### Changing keys

Give `Cookies` a list: the first key signs and seals new cookies, and every key is tried when reading.

```php
$keys = array_map(
    static fn(string $key): string => sodium_base642bin($key, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
    explode(',', (string) getenv('APP_KEYS')),   // "NEW,OLD"
);
$cookies = new Cookies($keys);
```

To change keys, put the new key first and keep the old one after it. Cookies made with the old key keep working, and
each one is rewritten with the new key the next time you set it. Once the old cookies have expired (their longest
`maxAge`), remove the old key. Remove it at once if it leaked: every cookie it made is then refused.

## Defaults and options

Every cookie is `HttpOnly` (page scripts cannot read it), `SameSite=Lax`, `Path=/`, and `Secure` when the request
came over HTTPS. Change them on the constructor:

```php
$cookies = new Cookies(
    keys: [$key],
    secure: true,          // true: always Secure; false: never; null (default): when the request is HTTPS
    sameSite: 'Strict',    // 'Lax' (default), 'Strict', 'None', or null for no SameSite attribute
    path: '/app',          // must start with /
    domain: 'example.org', // null (default): only the exact host that set it
);
```

- `SameSite=None` needs `Secure`, so `sameSite: 'None'` adds it, and `secure: false` with it is refused.
- Behind a proxy that ends TLS, the request reaches your server as HTTP: pass `secure: true`.
- `sameSite` and `secure` are checked when you build `Cookies`; a misspelling such as `'lax'` throws at once.

## Limits

- A name cannot be empty or hold spaces, control characters or any of `( ) < > @ , ; : \ " / [ ] ? = { }`.
  Such a name throws `InvalidArgumentException` naming the cookie.
- Browsers silently drop a cookie over 4096 bytes (`Cookies::MAX_BYTES`, name, value and attributes together), so
  setting one throws instead. Signed and sealed values are base64, a third longer than the value, plus about 60
  bytes. Keep large data on the server and put only an id in the cookie.
- `Cookies` sets one cookie per name on a response; setting the same name again replaces it.

## Cookies by hand

`Cookies` is built on `Raphp\Http\Cookie\ResponseCookie`, which you can use directly for a cookie that is neither
signed nor sealed, with attributes `Cookies` does not offer:

```php
use Raphp\Http\Cookie\CookieAttributes;
use Raphp\Http\Cookie\ResponseCookie;

$response->setCookie(new ResponseCookie('theme', 'dark', CookieAttributes::default()->withPath('/')->withMaxAge(86400)));
$theme = $request->getCookie('theme')?->getValue();   // a RequestCookie, or null
```

`CookieAttributes::default()` is `HttpOnly` and nothing else; `empty()` has no attribute. A name or value that cannot
be in a cookie (a space, a quote, a semicolon, a line break) throws `Raphp\Http\Cookie\InvalidCookieException`.
These classes have the names and methods of amphp/http's, so code written for those moves by changing its imports.

> **Note:** a signed or sealed cookie proves the server made it, not who sent it back. Anyone who copies the cookie
> can replay it until it expires. Use a short `maxAge` for anything that grants access.

## See also

- [Requests](requests.md) and [Responses](responses.md)
- [Cryptography](crypto.md), for what signing and sealing are
- [`Cookies`](../api/Http.md#cookies) in the API reference
