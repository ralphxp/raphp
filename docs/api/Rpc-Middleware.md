# `Raphp\Rpc\Middleware`

Generated from the code; do not edit by hand ([index](README.md)).

## ErrorMappingMiddleware

`final readonly class Raphp\Rpc\Middleware\ErrorMappingMiddleware` implements `Raphp\Rpc\RpcMiddleware`

Turns chosen exception classes into error responses with a framework code (FRAMEWORK 6.6), for
example `InvalidArgumentException` into `E_INVALID_PARAMS`. The first class in the map that the
exception is an instance of wins; the exception's message becomes the error's message. An
exception that matches nothing passes through unchanged. Put it in the inbound stack.

### ErrorMappingMiddleware::__construct()

```php
public function __construct(private array $map)
```

- `@param` array<class-string<Throwable>, ErrorCode> $map

### ErrorMappingMiddleware::process()

```php
public function process(
    Raphp\Rpc\RpcRequest $request,
    Raphp\Rpc\RpcHandler $next,
    ?Raphp\Async\Cancellation $cancellation = NULL,
): Raphp\Rpc\RpcResponse
```

## RetryMiddleware

`final readonly class Raphp\Rpc\Middleware\RetryMiddleware` implements `Raphp\Rpc\RpcMiddleware`

Repeats a failed call, but only a call to a method the catalog declares `#[Idempotent]` and only
for a failure that may go away by itself (FRAMEWORK 4.8). Anything else is tried once: a method
that is not marked could do its work twice, and an error about the call itself (bad params, an
unknown method, a rule of the application) would only repeat.

By default a failure is retried when it is `E_WORKER_UNAVAILABLE`, `E_WORKER_CRASHED` or
`E_TIMEOUT`. Between attempts it waits `$delay` seconds, doubling each time, and stops at once
if the caller cancels. Put it in the outbound stack.

### RetryMiddleware::__construct()

```php
public function __construct(
    private Raphp\Rpc\MethodCatalog $catalog,
    private int $maxAttempts = 3,
    private float $delay = 0.1,
    private array $retryOn = [\Raphp\Error\ErrorCode::WorkerUnavailable, \Raphp\Error\ErrorCode::WorkerCrashed, \Raphp\Error\ErrorCode::Timeout],
)
```

- `@param` int $maxAttempts how many times a call is tried in all, at least 1
- `@param` float $delay seconds before the second attempt, doubled before each later one
- `@param` list<ErrorCode> $retryOn the failures worth another attempt
- `@throws` InvalidArgumentException when the attempts are fewer than 1 or the delay is negative

### RetryMiddleware::process()

```php
public function process(
    Raphp\Rpc\RpcRequest $request,
    Raphp\Rpc\RpcHandler $next,
    ?Raphp\Async\Cancellation $cancellation = NULL,
): Raphp\Rpc\RpcResponse
```

## TimingMiddleware

`final readonly class Raphp\Rpc\Middleware\TimingMiddleware` implements `Raphp\Rpc\RpcMiddleware`

Logs how long each call took and how it ended (`ok`, an error code, or `exception`). It uses
the monotonic clock, because wall-clock time can step (FRAMEWORK 4.8).

### TimingMiddleware::__construct()

```php
public function __construct(private Psr\Log\LoggerInterface $logger)
```

### TimingMiddleware::process()

```php
public function process(
    Raphp\Rpc\RpcRequest $request,
    Raphp\Rpc\RpcHandler $next,
    ?Raphp\Async\Cancellation $cancellation = NULL,
): Raphp\Rpc\RpcResponse
```

## TraceIdMiddleware

`final readonly class Raphp\Rpc\Middleware\TraceIdMiddleware` implements `Raphp\Rpc\RpcMiddleware`

Gives every outgoing call a trace id when it has none, so log lines on both sides can be
matched. Put it in the outbound stack.

### TraceIdMiddleware::process()

```php
public function process(
    Raphp\Rpc\RpcRequest $request,
    Raphp\Rpc\RpcHandler $next,
    ?Raphp\Async\Cancellation $cancellation = NULL,
): Raphp\Rpc\RpcResponse
```
