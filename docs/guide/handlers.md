# Handlers

A handler is the code that answers a request once a [route](routing.md) matches. It receives the request and returns
a response.

## Writing a handler

A handler is a closure that takes a `Raphp\Http\Server\Request` and returns a `Response`:

```php
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Http\Router;

$server->route('GET', '/hello/{name}', static function (Request $request): Response {
    $name = Router::parameters($request)['name'];

    return new Response(body: "hello, {$name}\n");
});
```

- The handler gets the `Request`: method, path, query, headers and body. See [requests](requests.md).
- It returns a `Response`: status, headers and body. See [responses](responses.md).
- If it throws, the client gets a 500 and the error is logged. See [error handling](errors.md).

### A handler class

Instead of a closure, you can pass any object that implements `Raphp\Http\Server\RequestHandler`:

```php
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;
use Raphp\Http\Router;

final class ShowUser implements RequestHandler
{
    public function handleRequest(Request $request): Response
    {
        return new Response(body: 'user ' . Router::parameters($request)['id'] . "\n");
    }
}

$server->route('GET', '/users/{id}', new ShowUser());
```

## Handlers as methods of your own classes

Most applications group related handlers in a class that holds what they need (a logger, a service, some state).
Pass a method with PHP's first-class callable syntax, `$object->method(...)`. This is how `examples/http-server`
wires its JSON API:

```php
$api = new Api($supervisor, $feed, $stats, $logger);

$server->route('GET', '/api/health', $api->health(...));
$server->route('POST', '/api/primes', $api->primes(...));
```

And the class (shortened from `examples/http-server/src/Api.php`):

```php
final readonly class Api
{
    public function __construct(
        private Supervisor $supervisor,
        private Feed $feed,
        private Stats $stats,
        private LoggerInterface $logger,
        private float $jobTimeout = 30.0,
    ) {}

    public function health(): Response
    {
        return self::json(HttpStatus::OK, ['ok' => true, 'stats' => $this->stats->snapshot(0)]);
    }

    public function primes(Request $request): Response
    {
        // read and check the JSON body, then call the worker (below)
    }
}
```

A method that does not need the request, like `health()`, can leave the parameter out.

The objects are built once, when the program starts, and shared by every request. Keep per-request data in local
variables, not in properties, unless you mean to share it (like the counters in `Stats`).

## Async work inside a handler

Each request runs in its own fiber. When a handler waits (for a timer, a socket, another HTTP call, a worker), the
server serves other requests meanwhile. Use `Raphp\Async`'s functions to wait:

```php
use function Raphp\Async\delay;

$server->route('GET', '/slow', static function (Request $request): Response {
    delay(1.0);   // waits without blocking: other requests are served meanwhile

    return new Response(body: "slow done\n");
});
```

Measured with this route: a request to `/slow`, then one to a fast route, gave the fast answer after 2 ms and the
slow one after 1,003 ms.

To run several things at once inside one handler, start them with `async()` and wait for all of them:

```php
use Raphp\Http\Client\Request as ClientRequest;
use Raphp\Http\HttpClient;

use function Raphp\Async\async;
use function Raphp\Async\await;

$server->route('GET', '/both', static function (Request $request) use ($client): Response {
    [$a, $b] = await([
        async(fn() => $client->request(new ClientRequest('http://127.0.0.1:9000/a'))->getBody()->buffer()),
        async(fn() => $client->request(new ClientRequest('http://127.0.0.1:9000/b'))->getBody()->buffer()),
    ]);

    return new Response(body: $a . $b);
});
```

Two one-second calls made this way took 1,005 ms in total, not two seconds.

> **Warning:** A handler that blocks (`sleep()`, `file_get_contents()` on a large file, a long loop, a blocking
> database driver) stops **every** request until it is done. Read [the event loop](event-loop.md) for what blocks,
> and [filesystem](filesystem.md) for reading files without blocking. Heavy CPU work belongs in a worker.

## Calling a worker from a handler

Send CPU-heavy or risky work to a worker process with `Supervisor::call()`. The handler waits for the result without
blocking other requests. From `examples/http-server/src/Api.php`, shortened:

```php
private function call(string $method, array $params): Response
{
    try {
        $result = $this->supervisor->call(self::WORKER, $method, $params, $this->jobTimeout);
    } catch (WorkerCrashedException|WorkerUnavailableException $error) {
        return $this->failed(HttpStatus::SERVICE_UNAVAILABLE, 'the worker stopped during the request; it is being restarted, try again', $method, $error);
    } catch (RequestTimeoutException $error) {
        return $this->failed(HttpStatus::GATEWAY_TIMEOUT, 'the work took too long', $method, $error);
    } catch (RpcException $error) {
        return $this->failed(HttpStatus::INTERNAL_SERVER_ERROR, 'the work failed', $method, $error);
    }

    return self::json(HttpStatus::OK, $result);
}
```

Defining workers and calling them is explained in [calling workers](calling-workers.md). Turning worker errors into
HTTP statuses is in [error handling](errors.md#mapping-worker-errors-to-http-statuses).

## Concurrency between requests

- Requests are handled at the same time, up to `ServerLimits::$concurrentRequests` (1,000 by default). Past it, new
  requests wait for a free place. See [requests](requests.md#size-and-time-limits).
- Everything runs in one PHP process and one thread. Two handlers never run PHP code at the same instant, so you
  need no locks for plain PHP data. But a handler can be paused at any wait, and another one can run and change shared
  state before it resumes. Do not keep a value read before a wait and assume it is still true after it.
- A slow request does not slow the others, as long as it waits and does not block.

## See also

- [Middleware](middleware.md): code that runs around every handler.
- [`HttpServer::route()`](../api/Http.md#httpserverroute) in the API reference.
