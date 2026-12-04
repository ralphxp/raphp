# Sessions

A session keeps values for one visitor between requests: who is logged in, a cart, a flash message. The browser
holds only a random id in a cookie; the values stay on the server.

## Turning sessions on

Add the `Sessions` middleware, then get a request's session with `Session::of()`. Save this as
`apps/visits/main.php`:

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
use Raphp\Http\Session;
use Raphp\Http\Sessions;

require __DIR__ . '/../../vendor/autoload.php';

$logger = (new LoggerFactory())->create(LogLevel::Warning);
$server = new HttpServer($logger);
$server->addMiddleware(new Sessions());

$server->route('GET', '/', static function (Request $request): Response {
    $session = Session::of($request);
    $visits = $session->get('visits', 0) + 1;
    $session->set('visits', $visits);
    $user = $session->get('user', 'guest');

    return new Response(200, ['content-type' => 'text/plain'], "hello {$user}, visit {$visits}\n");
});
$server->route('POST', '/login/{name}', static function (Request $request): Response {
    $session = Session::of($request);
    $session->regenerate();   // a new id for the logged-in visitor
    $session->set('user', Router::parameters($request)['name']);

    return new Response(303, ['location' => '/']);
});
$server->route('POST', '/logout', static function (Request $request): Response {
    Session::of($request)->clear();

    return new Response(303, ['location' => '/']);
});
$server->expose('127.0.0.1:8080');

$kernel = new Kernel($logger);
$server->attach($kernel);
exit($kernel->run(static function (Kernel $kernel) use ($server): void {
    $server->start();
    $kernel->awaitStop();
}));
```

With `curl -b jar -c jar` (so curl keeps the cookie), the answers are:

```text
GET  /            hello guest, visit 1
GET  /            hello guest, visit 2
POST /login/ada
GET  /            hello ada, visit 3
POST /logout
GET  /            hello guest, visit 1
```

The first response sets the cookie and marks itself private:

```text
set-cookie: session=xos9mFZADIpn6whwZZQKo5xbIDm_kwLKAMiMlbPlPLJBBxfF; Path=/; HttpOnly; SameSite=Lax
cache-control: private
```

> **Note:** this sample changes state on a plain `POST` with no protection against other sites posting to it.
> Real forms need CSRF protection.

## Reading and writing values

```php
$session = Session::of($request);

$session->get('cart', []);     // the value, or the default when there is none
$session->has('user');         // true or false
$session->all();               // every value, by key
$session->set('cart', ['tea']);
$session->remove('cart');
```

Values can be anything PHP can `serialize()`. Keep them small: scalars and arrays, or an id that points at data you
keep elsewhere. The values are saved when your handler returns.

A visitor gets a session, and a cookie, only when you `set()` something. Reading a value from a visitor without a
session gives the default and creates nothing, so pages that only read cost nothing for new visitors.

## Logging in and out

- **Log in:** call `regenerate()` before you store who the visitor is. The session keeps its values under a new
  id, and the old id stops working at once. An id someone saw earlier, or planted in the visitor's browser, is then
  worth nothing.
- **Log out:** call `clear()`. The values are deleted and the cookie with them. A later `set()` in the same
  request starts a new session with a new id.

[Authentication](authentication.md) does both for you, with password checks and guarded pages.

## Requests of one visitor take turns

The first `get()` or `set()` in a request locks that visitor's session until the response is ready. A second request
from the same browser (another tab, a burst of AJAX calls) waits at its own first `get()`. So this counter never
loses a count, even with requests in flight at the same time:

```php
$session->set('count', $session->get('count', 0) + 1);
```

Requests that never touch the session do not wait. When a slow handler has finished with the session, let the
others go on with `save()`:

```php
$session->set('report', 'started');
$session->save();      // saved now; other requests of this visitor go on
$data = $this->buildReport();   // slow work
```

A later `get()` or `set()` in the same request locks the session again and reads it afresh, with what other requests
changed meanwhile.

## When a session ends

A session ends, and its id stops working:

- after 30 minutes without a request that uses it (`idleTimeout`, in seconds);
- 8 hours after it began, however much it is used (`maxAge`);
- when you call `clear()`, or when the last value is removed.

The browser's cookie has no expiry of its own; it goes when the browser session ends. An id the server does not know
(ended, or made up) is never taken up: if you `set()` something, the visitor gets a new session with a new id.

Nothing is saved when the handler fails: an exception, or any 5xx response, leaves the session as it was.

## Options

```php
use Raphp\Http\Cookies;
use Raphp\Http\MemorySessionStorage;

$server->addMiddleware(new Sessions(
    storage: new MemorySessionStorage(maxSessions: 50_000, lifetime: 3600),
    idleTimeout: 3600,        // seconds unused, default 1800
    maxAge: 86_400,           // seconds in all, default 28 800
    maxBytes: 16_384,         // the largest session, serialized; default 8192
    cookieName: 'sid',        // default 'session'
    cookies: new Cookies(secure: true, sameSite: 'Strict'),   // the cookie's attributes
));
```

The cookie has the [cookie defaults](cookies.md#defaults-and-options): `HttpOnly`, `SameSite=Lax`, `Path=/`, and
`Secure` when the request came over HTTPS. Behind a proxy that ends TLS, pass `cookies: new Cookies(secure: true)`.

### Where sessions live

By default sessions live in the master's memory (`MemorySessionStorage`). The master is one process, so every
request sees the same sessions. It keeps at most 10,000; past that, the least recently used session is dropped. A
store full of 1 KB sessions holds about 16 MB, and stays at that however many sessions visitors start.

> **Warning:** sessions in memory are lost when the program restarts, and every visitor is logged out.

Any other place works through `Raphp\Http\SessionStorage`: two methods, `read(string $id): array` and
`write(string $id, array $data): void`, where writing `[]` deletes. They are the methods of Amp's interface of the same
name, so a storage written for Amp changes its import only. Raphp checks the idle and age limits itself, whatever the
storage. Requests of one browser take turns within one process; with several HTTP processes and a shared storage, two
processes may still change one session at once, and the last to save wins.

## Limits

- `set()` throws `SessionException` when the session would be over `maxBytes` ("the session would be 1096 bytes,
  over its limit of 1000"), and keeps what it had. Keep large data elsewhere and only its id in the session.
- `Session::of()` throws `LogicException` when the server has no `Sessions` middleware.
- Values are serialized when saved. An object you change after `set()` is saved as it is when the handler
  returns, but its size is checked again then: a session grown past the limit fails the request with a 500.

## See also

- [Cookies](cookies.md)
- [Middleware](middleware.md)
- [`Session`](../api/Http.md#session) and [`Sessions`](../api/Http.md#sessions) in the API reference
