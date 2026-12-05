# Middleware

A middleware is code that runs around every request: before the handler, after it, or instead of it. Use it for
things every route needs, such as logging, timing, counting or checking a token.

## Adding a middleware

A middleware implements `Raphp\Http\Server\Middleware` (the interface Amp's server had). Add one with `addMiddleware()`, before `start()`. This one, from
`examples/http-server/src/CountRequests.php`, counts requests:

```php
use Raphp\Http\Server\Middleware;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;

/** A middleware: counts the requests for the stats. */
final readonly class CountRequests implements Middleware
{
    public function __construct(private Stats $stats) {}

    public function handleRequest(Request $request, RequestHandler $requestHandler): Response
    {
        ++$this->stats->requests;

        return $requestHandler->handleRequest($request);
    }
}
```

```php
$server->addMiddleware(new CountRequests($stats));
```

`$requestHandler` is "the rest of the chain": the next middleware, and in the end the router and your handler. Call
`$requestHandler->handleRequest($request)` to go on, and return what it gives you, or a response of your own.

## Writing a middleware

### Before and after the handler

Code before the call runs before the handler; code after it sees the response. This one times each request, adds a
header and logs a line:

```php
use Psr\Log\LoggerInterface;

final class Timing implements Middleware
{
    public function __construct(private LoggerInterface $logger) {}

    public function handleRequest(Request $request, RequestHandler $next): Response
    {
        $started = hrtime(true);
        $response = $next->handleRequest($request);
        $response->setHeader('x-took-ms', (string) round((hrtime(true) - $started) / 1e6));
        $this->logger->info('request', ['method' => $request->getMethod(), 'path' => $request->getUri()->getPath(), 'status' => $response->getStatus()]);

        return $response;
    }
}
```

It logs: `[2026-12-02T17:43:45.376+00:00] web.INFO: request {"method":"GET","path":"/users/9","status":200}`.

### Answering instead of the handler

Return a response without calling `$next` to stop the request there:

```php
use Raphp\Http\HttpStatus;

final class RequireToken implements Middleware
{
    public function __construct(private string $token) {}

    public function handleRequest(Request $request, RequestHandler $next): Response
    {
        if ($request->getHeader('authorization') !== "Bearer {$this->token}") {
            return new Response(HttpStatus::UNAUTHORIZED, ['content-type' => 'text/plain'], "Unauthorized\n");
        }

        return $next->handleRequest($request);
    }
}
```

> **Note:** A middleware applies to every route; there are no per-route or per-group middleware. To protect only some
> paths, check `$request->getUri()->getPath()` in the middleware, or do the check in those handlers.

### Passing data to the handler

Store a value on the request with `$request->setAttribute('user', $user)`; the handler reads it with
`$request->getAttribute('user')`. Use names of your own, not `raphp.*`.

## Order

Middleware runs in the order added: **the first added is the outermost**. With two middleware that print when they
are entered and left:

```php
$server->addMiddleware(new Tag('outer'));
$server->addMiddleware(new Tag('inner'));
```

a request prints `outer in`, `inner in`, then (after the handler) `inner out`, `outer out`.

Every request goes through every middleware, including the ones the router answers itself (404, 405).

## The error boundary

Raphp adds one layer of its own, **inside** all of yours, right around the router and your handlers:

```
your first middleware
  ...
    your last middleware
      error boundary
        router -> handler
```

What it covers:

- A handler that throws is logged (`an HTTP handler failed`, with the method, the path and the exception) and
  answered **500** `Internal server error`. The server carries on.
- An `HttpErrorException` thrown by a handler becomes a plain-text answer with its status and reason, without
  being logged: `throw new HttpErrorException(403, 'Members only')` gives a 403 `Members only`.

So your middleware always gets a response back from `$next`, even when the handler failed. A logging middleware sees
the 500.

> **Warning:** The boundary does not cover your middleware. An exception thrown **by a middleware** goes to the
> server, which logs `a request handler failed: ...` and answers 500 with its plain error page. Catch errors in your
> own middleware if you want a different answer.

More in [error handling](errors.md).

## What the server adds

Outside yours, the server compresses responses (see [responses](responses.md#compression)); the request concurrency
limit and the check of allowed methods (see [routing](routing.md#methods)) are part of the server and the router.

## See also

- [Handlers](handlers.md) and [error handling](errors.md).
- [`HttpServer::addMiddleware()`](../api/Http.md#httpserveraddmiddleware) in the API reference.
