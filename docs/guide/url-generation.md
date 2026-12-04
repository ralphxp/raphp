# URL Generation

Name your routes, then build their URLs from the name and the values. You never write a path by hand, and any value
(spaces, slashes, emoji) comes back to the route unchanged. Signed URLs give out links that stop working when changed
or when they expire.

## Building URLs

Save this as `apps/links/main.php`:

```php
<?php

declare(strict_types=1);

use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Core\Kernel;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Http\HttpServer;
use Raphp\Http\Router;
use Raphp\Http\UrlSigner;

require __DIR__ . '/../../vendor/autoload.php';

$logger = (new LoggerFactory())->create(LogLevel::Warning);
$server = new HttpServer($logger);
$key = sodium_base642bin((string) getenv('APP_KEY'), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
$signer = new UrlSigner([$key]);
$urls = $server->urls(base: (string) getenv('APP_URL'), signer: $signer);

$server->route('GET', '/', static fn(Request $request): Response => new Response(body: implode("\n", [
    $urls->path('user', ['id' => 42], ['tab' => 'posts']),
    $urls->path('file', ['name' => 'Q3 report/final.pdf']),
    $urls->absolute('user', ['id' => 42]),
    $urls->signed('invoice', ['id' => 7], seconds: 600),
]) . "\n"), name: 'home');

$server->route('GET', '/users/{id}', static fn(Request $request): Response => new Response(body: 'user ' . Router::parameters($request)['id'] . "\n"), name: 'user');
$server->route('GET', '/files/{name}', static fn(Request $request): Response => new Response(body: 'file ' . Router::parameters($request)['name'] . "\n"), name: 'file');
$server->route('GET', '/invoices/{id}', $signer->protect(
    static fn(Request $request): Response => new Response(body: 'invoice ' . Router::parameters($request)['id'] . "\n"),
), name: 'invoice');

$server->expose('127.0.0.1:8080');
$kernel = new Kernel($logger);
$server->attach($kernel);
exit($kernel->run(static function (Kernel $kernel) use ($server): void {
    $server->start();
    $kernel->awaitStop();
}));
```

Run it with a key ([Cookies](cookies.md#keys) shows how to make one) and the public address:

```sh
export APP_KEY=...   # base64 of Crypto::newKey()
export APP_URL=http://127.0.0.1:8080
php apps/links/main.php
```

`curl http://127.0.0.1:8080/` answers:

```text
/users/42?tab=posts
/files/Q3%20report%2Ffinal.pdf
http://127.0.0.1:8080/users/42
http://127.0.0.1:8080/invoices/7?expires=1796240734&signature=6raDh3L0lxi_XCBsBcykAXYZ3oWjFvmPP4H3hJ6RbyY
```

and each of those URLs reaches its route: `user 42`, `file Q3 report/final.pdf`, `user 42`, `invoice 7`.

`$server->urls()` knows every named route, including those added after it was called, so you can make it first and
use it in any handler.

## Paths

```php
$urls->path('user', ['id' => 42]);                          // /users/42
$urls->path('user', ['id' => 42], ['tab' => 'posts']);      // /users/42?tab=posts
$urls->path('search', [], ['tag' => ['php', 'rust']]);      // /search?tag=php&tag=rust
```

- Each `{name}` of the pattern needs a value; a missing, empty or unknown parameter throws `InvalidArgumentException`
  ("the route "user" (/users/{id}) needs the parameter "id""). Put extra values in the query.
- Values are encoded as one segment each, `/` included (`%2F`), and the router decodes them back.
- In the query, a list repeats its key, which `$request->getQueryParameterArray('tag')` reads back. `null` values are
  left out; `true` and `false` become `1` and `0`.

## Absolute URLs

E-mails and redirects to other hosts need the full address. Give the public base once:

```php
$urls = $server->urls(base: 'https://example.org');
$urls->absolute('user', ['id' => 42]);   // https://example.org/users/42
```

The base is the address visitors use, not the one the server listens on. Behind a proxy that serves the
application under a prefix, include it: `https://example.org/app`. A base that is not `http://` or `https://` with a
host, or that has a query, throws `InvalidArgumentException`. `absolute()` without a base throws `LogicException`.

## Signed URLs

A signed URL carries an expiry and a signature over its path and query. Use it for links you hand out: a download, a
confirmation e-mail, an unsubscribe link.

1. Make a `UrlSigner` with your key, and pass it to `urls()`.
2. Wrap the route's handler in `$signer->protect(...)`.
3. Make links with `$urls->signed($name, $parameters, $query, seconds: 600)`.

The protected route answers 403 unless the link is exactly as signed and has not expired:

| Request | Answer |
|---|---|
| The link as given, in time | the handler runs |
| Anything in the path or the query changed, or another parameter added | `This link has been changed, or was not made here.` |
| No signature | `This link is not signed.` |
| After `seconds` | `This link has expired.` |

To check a request yourself, `$signer->check($request)` returns the reason, or null when the link is good.

- The signature covers the path and the query, not the host, so the same link works behind a proxy.
- Anyone who has the link can use it until it expires. Keep `seconds` short for anything sensitive.
- Keys rotate as with cookies: `new UrlSigner([$newKey, $oldKey])` signs with the first and accepts both.
- `expires` and `signature` are taken: a query that uses them throws `InvalidArgumentException`.

## See also

- [Routing](routing.md#named-routes)
- [`UrlGenerator`](../api/Http.md#urlgenerator) and [`UrlSigner`](../api/Http.md#urlsigner) in the API reference
