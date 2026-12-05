# Routing

A route connects an HTTP method and a path to the code that answers it. You add routes to a `Raphp\Http\HttpServer`
before you start it.

## Defining routes

Call `route()` with the method, the path pattern and a handler. This is a complete server:

```php
<?php

declare(strict_types=1);

use Raphp\Http\HttpStatus;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Core\Kernel;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Http\HttpServer;
use Raphp\Http\Router;

require __DIR__ . '/../../vendor/autoload.php';

$logger = (new LoggerFactory())->create(LogLevel::Info);
$server = new HttpServer($logger);

$server->route('GET', '/', static fn(Request $request): Response => new Response(body: "home\n"));
$server->route('GET', '/users/{id}', static function (Request $request): Response {
    $id = Router::parameters($request)['id'];

    return new Response(HttpStatus::OK, ['content-type' => 'text/plain; charset=utf-8'], "user {$id}\n");
});
$server->route('DELETE', '/users/{id}', static fn(Request $request): Response => new Response(HttpStatus::NO_CONTENT));

$server->expose('127.0.0.1:8080');
$kernel = new Kernel($logger);
$server->attach($kernel);   // the server stops in order when the program stops

exit($kernel->run(static function (Kernel $kernel) use ($server): void {
    $server->start();
    $kernel->awaitStop();   // serve until Ctrl-C or SIGTERM
}));
```

```sh
curl http://127.0.0.1:8080/users/42      # user 42
```

- `Request` and `Response` are Raphp's own (`Raphp\Http\Server\...`, since P10.4), with the method names Amp's had.
- Add every route before `start()`. The `Kernel` and its stop sequence are explained in [lifecycle](lifecycle.md).
- What a handler can be, and what it can do, is in [handlers](handlers.md).

## Methods

The method is an upper-case HTTP method: `GET`, `POST`, `PUT`, `PATCH`, `DELETE`, `OPTIONS`. Lower case is refused
with an `InvalidArgumentException` when you add the route. Add one route per method; there is no "any method" route.

> **Note:** The server answers only `GET`, `POST`, `PUT`, `PATCH`, `HEAD`, `OPTIONS` and `DELETE`. A request with
> another method (`PROPFIND`, for example) is answered **501** before routing, even if you added a route for it.

### HEAD requests

You do not need a `HEAD` route. When a path has no `HEAD` route, its `GET` route answers, and the body is not sent.
Add a `HEAD` route only if you want to answer it differently.

## Route parameters

A path segment written `{name}` matches any one segment. Read the values with `Router::parameters()`:

```php
$server->route('GET', '/files/{dir}/{name}', static function (Request $request): Response {
    ['dir' => $dir, 'name' => $name] = Router::parameters($request);

    return new Response(body: "dir={$dir} name={$name}\n");
});
```

- Values are strings, already URL-decoded: `/users/ana%20maria` gives `ana maria`.
- A parameter is a whole segment. `/users/{id}` does not match `/users/42/` or `/users/42/orders`.
- Check and convert values yourself (`ctype_digit($id)`, `(int) $id`). The router does not do it.
- `Router::parameters()` returns `[]` for a request that matched no route.

- The path is split at its slashes first, then each segment is decoded. So `%2F` stays inside its segment:
  `/users/a%2Fb` gives `id` = `a/b`, and `/files/a%2Fb` does not match `/files/{dir}/{name}` (404).
  [URL generation](url-generation.md) encodes values this way, so any text comes back unchanged.

## Not found and method not allowed

The router answers these itself, with a short plain-text body:

| Request | Answer |
|---|---|
| a path no route matches | **404** `Not found` |
| a path that has routes, but not for this method | **405** `Method not allowed`, with an `Allow` header |

With the server above, `POST /users/42` is answered `405` with `Allow: DELETE, GET`. The methods in `Allow` are
sorted.

To change these answers (a JSON 404, say), use a [middleware](middleware.md) that looks at the status of the
response.

## Route order

Routes are tried in the order you add them, and **the first match wins**. Add specific routes before general ones:

```php
$server->route('GET', '/users/me', $showCurrentUser);   // first: wins for /users/me
$server->route('GET', '/users/{id}', $showUser);
```

If you add them the other way round, `/users/{id}` answers `/users/me` with `id = "me"`, and the `/users/me` route
is never reached. Nothing warns you.

## What a pattern may contain

A pattern is a path that starts with `/`. Each segment is either `{name}` or literal text made of letters, digits and
`. _ ~ ! $ & ' ( ) * + , ; = : @ % -`.

- `/` alone is allowed. A trailing slash is part of the pattern: `/docs/` matches `/docs/`, not `/docs`.
- A parameter name starts with a letter or `_`, then letters, digits or `_`. A name may appear once per pattern.
- A segment cannot mix text and a parameter: `/report-{year}` is refused.
- `*` is plain text, not a wildcard. There are no optional segments and no regular expressions.
- The query string is never part of the match: `/users/42?x=1` matches `/users/{id}`.

A bad pattern, a bad method, or the same method and pattern twice throws an `InvalidArgumentException` from
`route()`, so you find out when the program starts.

## Named routes

Give a route a name to build its URL instead of writing it out:

```php
$server->route('GET', '/users/{id}', $showUser, name: 'user');
$urls = $server->urls();
$urls->path('user', ['id' => 42]);   // "/users/42"
```

Names are letters, digits and `_ . : -`, and each is used once. See [URL generation](url-generation.md).

## WebSocket routes

`HttpServer::websocket()` adds a `GET` route the same way, with the same pattern rules. See [WebSockets](websockets.md).

## See also

- [Handlers](handlers.md): what runs when a route matches.
- [`HttpServer::route()`](../api/Http.md#httpserverroute) and [`Router`](../api/Http.md#router) in the API reference.
