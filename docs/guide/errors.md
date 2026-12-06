# Error Handling

What happens when something fails: in an HTTP handler, in a worker, or in the framework itself, and how to turn each
failure into the right answer for the client.

## Exceptions in a handler

You do not need a try/catch in every handler. If a handler throws, the server catches it:

```php
$server->route('GET', '/boom', static fn(): Response => throw new RuntimeException('database is down'));
```

- The client gets **500** with the plain-text body `Internal server error`, or an [error page](#error-pages) in an
  application run by `raphp`. The exception message is not shown to the client.
- The error is logged at `error` level, with the method, the path and the exception:

  ```
  [2026-12-02T17:42:09.559+00:00] raphp.ERROR: an HTTP handler failed {"method":"GET","path":"/boom","exception":"[object] (RuntimeException(code: 0): database is down at /app/main.php:53)"}
  ```

- The server carries on. Other requests are not affected.

### Choosing the status from a handler

Throw `Raphp\Http\Server\HttpErrorException` to answer with a given status and a short text, without a log line:

```php
use Raphp\Http\HttpStatus;
use Raphp\Http\Server\HttpErrorException;

$server->route('GET', '/members', static fn(): Response => throw new HttpErrorException(HttpStatus::FORBIDDEN, 'Members only'));
```

The client gets `403` with the body `Members only`. For anything more (a JSON error body, say), return a response
instead of throwing.

Headers for the answer go in the fourth argument, such as `Retry-After` for a 429 or `WWW-Authenticate` for a 401:

```php
throw new HttpErrorException(HttpStatus::TOO_MANY_REQUESTS, 'Slow down', null, ['retry-after' => '30']);
```

## The error boundary

Both behaviours above come from the error boundary, a layer Raphp puts around the router and every handler. It sits
inside all of your [middleware](middleware.md#the-error-boundary), so:

- it covers every handler;
- without [error pages](#error-pages) it does **not** cover your middleware: an exception thrown by a middleware is
  answered 500 by the server and logged. With error pages, a second boundary sits outside your middleware and gives
  that exception a page too;
- requests refused before routing (body or header too large, unknown method) are answered by the server. See
  [requests](requests.md#size-and-time-limits).

A WebSocket handler that throws is logged and its connection closed with code 1011.

## Error pages

An application run by `raphp` answers errors with pages instead of plain text. So does a server you set up with
`$server->useErrorPages(new ErrorPages($directory, debug: false, logger: $logger))`.

The same answer covers three cases:

- a handler or a middleware throws: **500**;
- a handler throws `HttpErrorException`: its status, and its reason as the message;
- no route matches the path: **404**, or **405** with its `allow` header.

**HTML or JSON.** A client whose `Accept` header prefers `application/json` (or any `+json` type) to `text/html` gets
JSON:

```json
{"error":{"status":500,"message":"Internal Server Error","request_id":"4bf92f3577b34da6a3ce929d0e0e4736"}}
```

Every other client, a browser included, gets an HTML page. Error answers carry `cache-control: no-store`.

**Your own pages.** `resources/errors/404.php` answers a 404, `500.php` a 500, and so on for any status: the template
has the first two. A page is PHP that prints HTML. It is given these variables:

| Variable | What it holds |
|---|---|
| `$status` | the status code |
| `$title` | the status's reason, such as `Not Found` |
| `$message` | the `HttpErrorException`'s reason, or the title |
| `$requestId` | the id in the log line |
| `$details` | the exception, in debug only (below) |
| `$e` | escapes a string for HTML: `<?= $e($message) ?>` |

A status without a page gets Raphp's plain page. If your page itself throws, Raphp's page is sent instead, and the
failure is logged.

**The request id.** Every 500 is logged at `error` level with the request's id and the stack trace:

```
[...] raphp.ERROR: an HTTP handler failed {"method":"GET","path":"/boom","request_id":"4bf92f35...","exception":"[object] (RuntimeException(code: 0): ...)","trace":"#0 ..."}
```

The page shows the same id, so a user can quote it and you can find the line. With
[`RequestTracing`](tracing.md) the id is the request's trace id: it is also in the `X-Request-Id` header and in every
other log line of that request. Without it, a new id is made for the error.

**Details only in debug.** When `app.debug` is true (`APP_DEBUG=true` in `.env`), the answer adds the exception's
class, message, file, line and trace: `$details` in a page, `details` in JSON. Keep it false wherever clients you do
not trust can reach the server, because a trace shows your code and its paths.

An `HttpErrorException` is not a failure: it is not logged, and it never has details. Client mistakes the server
catches before your code runs (a body over the limit, a malformed request) are answered by the server as before.

## Raphp's exceptions

Every exception Raphp throws on purpose extends `Raphp\Error\RaphpException`, so one `catch (RaphpException $e)`
catches them all. Each module has its own, in its namespace: `HttpClientException` ([HTTP client](http-client.md)),
`NetworkException` ([networking](networking.md)), `InvalidConfigException` ([configuration](configuration.md)),
`SpawnException`, `CryptoException`, and others.

### Errors between processes

Errors that cross from a worker to the master extend `Raphp\Error\RpcException`. Each has a fixed code, read with
`wireCode()`, from the `ErrorCode` enum:

| Exception | `ErrorCode` | Wire code | Means |
|---|---|---|---|
| `MethodNotFoundException` | `MethodNotFound` | `E_METHOD_NOT_FOUND` | the worker has no such method |
| `InvalidParamsException` | `InvalidParams` | `E_INVALID_PARAMS` | the parameters do not fit the method |
| `RequestCancelledException` | `Cancelled` | `E_CANCELLED` | the call was cancelled |
| `RequestTimeoutException` | `Timeout` | `E_TIMEOUT` | the call did not finish in time |
| `WorkerCrashedException` | `WorkerCrashed` | `E_WORKER_CRASHED` | the worker died during the call; the work may or may not have run |
| `WorkerUnavailableException` | `WorkerUnavailable` | `E_WORKER_UNAVAILABLE` | no worker can take the call now (not ready, or its queue is full) |
| `PayloadTooLargeException` | `PayloadTooLarge` | `E_PAYLOAD_TOO_LARGE` | a message is larger than the limit |
| `ProtocolException` | `Protocol` | `E_PROTOCOL` | a malformed message |
| `InternalErrorException` | `Internal` | `E_INTERNAL` | an unexpected failure |

An exception thrown in a worker method that is not an `RpcException` reaches the caller as an
`InternalErrorException` with a message that says nothing about it; the worker logs the real exception. This keeps
internal details (paths, SQL) out of the master.

## Your own error codes

To tell the caller *what kind* of failure happened, throw an `ApplicationException` with a code of your own. The
code starts with `E_APP_`, then capital letters, digits and `_`. From `examples/docs-site/src/DocsService.php`, a
worker method:

```php
use Raphp\Error\ApplicationException;

public const string NOT_FOUND = 'E_APP_NOT_FOUND';

#[RpcMethod('docs.page'), Idempotent]
public function page(string $address): string
{
    try {
        $page = $this->library->page($address);
    } catch (PageNotFoundException $missing) {
        throw new ApplicationException(self::NOT_FOUND, $missing->getMessage());
    }

    return $this->layout->page($address, $page, $this->library->pages());
}
```

The caller gets an `ApplicationException` with the same `wireCode()`, message and `data` (the optional third argument,
anything JSON can hold). A code that does not match `E_APP_[A-Z0-9_]+` throws an `InvalidArgumentException` when you
build the exception. The stack trace and the previous exception stay in the worker.

## Mapping worker errors to HTTP statuses

Catch the specific exceptions first, then `RpcException` for the rest. From `examples/docs-site/src/Site.php`:

```php
try {
    $body = $this->supervisor->call(DocsService::WORKER, $method, $params, $this->timeout);
} catch (ApplicationException $error) {
    if ($error->wireCode() === DocsService::NOT_FOUND) {
        return self::notFound();
    }

    return $this->failed(HttpStatus::INTERNAL_SERVER_ERROR, $method, $error);
} catch (WorkerCrashedException|WorkerUnavailableException $error) {
    return $this->failed(HttpStatus::SERVICE_UNAVAILABLE, $method, $error);
} catch (RequestTimeoutException $error) {
    return $this->failed(HttpStatus::GATEWAY_TIMEOUT, $method, $error);
} catch (RpcException $error) {
    return $this->failed(HttpStatus::INTERNAL_SERVER_ERROR, $method, $error);
}
```

A sensible mapping:

| Failure | HTTP status |
|---|---|
| your own `E_APP_*` codes | what they mean: 404, 409, 422, ... |
| `WorkerCrashedException`, `WorkerUnavailableException` | 503: the worker is restarted by itself; the client can try again |
| `RequestTimeoutException` | 504 |
| any other `RpcException` | 500 |

The `examples/http-server` API also logs each failure as a warning, with its code, and sends the code in the JSON body
(`{"error": "...", "code": "E_WORKER_CRASHED"}`), so a client can tell the cases apart.

> **Note:** After `WorkerCrashedException` you cannot know whether the work ran. Retry automatically only for work
> that is safe to repeat. See [calling workers](calling-workers.md).

## See also

- [Logging](logging.md): where these errors are written.
- [`Raphp\Error`](../api/Error.md) in the API reference.
