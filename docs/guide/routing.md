# Routing

A route connects an HTTP method and a path to the code that answers it. You add routes to a `Raphp\Http\HttpServer`
before you start it. In an application made from the template, `routes/web.php` does that through a registrar with
groups and controllers: [Routes files](#routes-files-groups-and-controllers), below. The pattern rules are the same.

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

## Routes files: groups and controllers

An application made from the template ([Your First Application](first-application.md)) declares its routes in
`routes/web.php`, a file that returns a closure. Its first parameter is a `Raphp\Http\Routes`; ask for anything else
the container holds by its type:

```php
<?php

declare(strict_types=1);

use App\Http\Controllers\NoteController;
use App\Http\Middleware\RequireLogin;
use Raphp\Http\Routes;
use Raphp\Http\Server\Response;

return static function (Routes $routes): void {
    $routes->get('/', static fn(): Response => new Response(body: 'home'), name: 'home');

    $routes->group(prefix: '/notes', middleware: [RequireLogin::class], name: 'notes.', routes: static function (Routes $notes): void {
        $notes->get('', [NoteController::class, 'list'], name: 'list');          // GET /notes, named notes.list
        $notes->get('/{id}', [NoteController::class, 'show'], name: 'show');     // GET /notes/{id}
        $notes->match(['PUT', 'PATCH'], '/{id}', [NoteController::class, 'save']);
        $notes->delete('/{id}', [NoteController::class, 'delete'], name: 'delete');
    });
};
```

| Method | Adds |
|---|---|
| `get`, `post`, `put`, `patch`, `delete` | a route for that method (a `GET` route answers `HEAD` too) |
| `match(['PUT', 'PATCH'], ...)` | one handler for several methods; the name goes to the first |
| `group(routes:, prefix:, middleware:, name:)` | routes that share a path prefix, middleware and a name prefix; groups nest |
| `middleware(...)` | middleware around every route of the server, outside any group's |

- A **handler** is a closure taking the `Request`, a `RequestHandler`, or a controller `[Class::class, 'method']`.
- A **controller** is made by the container once, when the route is declared, with what its constructor asks for,
  and shared by every request: keep no request's state in it. A class or a method that does not exist stops the
  start with a clear message; a controller method that returns no `Response` is answered 500 with the reason logged.
- **Middleware** of a group runs inside the server's own, the outer group's outside the inner's. A middleware given by
  its class is made by the container.
- **Paths** are joined with one slash: `prefix: 'notes/'` and `'/{id}'` make `/notes/{id}`; an empty path is the
  group's prefix itself.

There is no static `Route::` facade: Raphp keeps no global state, only the registrar each routes file is given.

## Listing the routes: `raphp routes`

`raphp routes` prints the routes the application serves, in the order they are matched, from every routes file and
every `with` line (`withHealth()`, `withMetrics()`); `--json` gives a list of `{method, pattern, name}`.

```
$ vendor/bin/raphp routes
METHOD  PATH           NAME
GET     /              home
GET     /notes/{id}    notes.show
GET     /metrics
GET     /health
GET     /health/ready
```

It builds the application as `serve` does, without starting anything, so a mistake in a routes file (a route given
twice) is reported here too.

## See also

- [Handlers](handlers.md): what runs when a route matches.
- [`HttpServer::route()`](../api/Http.md#httpserverroute), [`Router`](../api/Http.md#router) and [`Routes`](../api/Http.md#routes) in the API reference.
