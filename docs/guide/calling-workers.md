# Calling Workers

The master calls a worker method by name with `Supervisor::call()` and gets its result back. This page covers waiting
for the worker, progress, cancellation, timeouts, and every error a call can end with. How to write the worker is in
[defining workers](workers.md).

## Making a call

```php
$result = $supervisor->call('counter', 'count.to', ['to' => 3]);
```

The signature of [`Supervisor::call()`](../api/Supervisor.md#supervisorcall):

```php
public function call(string $worker, string $method, array $params = [], ?float $timeout = null, ?Closure $onProgress = null, ?Cancellation $cancellation = null): mixed
```

- `$worker` is the name you gave the `WorkerDefinition`. An unknown name throws `InvalidArgumentException`.
- `$params` must have named keys. A list such as `[3]` throws `InvalidArgumentException` before anything is sent.
- The call suspends only the current fiber. The rest of the master keeps running, and several calls can be in flight
  at once. They may finish in any order.

The samples on this page use this worker service, set up as in [defining workers](workers.md#a-complete-example):

```php
use Raphp\Async\Cancellation;
use Raphp\Rpc\Attribute\Idempotent;
use Raphp\Rpc\Attribute\RpcMethod;
use Raphp\Rpc\ProgressReporter;
use function Raphp\Async\delay;

final class CountService
{
    #[RpcMethod('count.to')]
    public function to(int $to, ?ProgressReporter $progress = null, ?Cancellation $cancellation = null): int
    {
        for ($i = 1; $i <= $to; $i++) {
            delay(0.1, true, $cancellation);
            $progress?->report(['done' => $i, 'of' => $to]);
        }

        return $to;
    }

    #[RpcMethod('count.pid'), Idempotent]
    public function pid(): int
    {
        return getmypid();
    }

    #[RpcMethod('count.crash')]
    public function crash(): never
    {
        exit(1); // stands in for a fatal error or a segfault
    }
}
```

## Waiting for the worker to be ready

You do not have to wait before calling. A call waits on its own until a worker is ready, for up to the definition's
`readyTimeout` (5 seconds by default), and then fails with `E_WORKER_UNAVAILABLE`.

To wait at start-up, for example before you open a window or a port:

```php
$supervisor->start();
$supervisor->awaitReady('counter');   // every member of the pool has finished its handshake
```

`awaitReady()` throws `WorkerUnavailableException` when a member is degraded or the supervisor is stopping. It takes an
optional `Cancellation`.

## Progress

In the worker, ask for a `ProgressReporter` parameter and call `report()` with named fields. In the master, pass
`onProgress`:

```php
$result = $supervisor->call(
    'counter',
    'count.to',
    ['to' => 3],
    onProgress: static function (array $progress): void {
        echo "{$progress['done']} of {$progress['of']}\n";
    },
);
echo "result: {$result}\n";
```

This prints `1 of 3`, `2 of 3`, `3 of 3`, then `result: 3`.

- The callback gets the reported fields, and as a second argument the event's name (`progress`).
- It runs on the connection's read loop, so keep it short. If it throws, the error is logged and the call goes on.
- `report()` with a list (`[1, 2]`) instead of named fields makes the call fail with `E_INTERNAL`.

## Cancelling a call

Pass any `Raphp\Async\Cancellation`. A `DeferredCancellation` is the usual one:

```php
use Raphp\Async\DeferredCancellation;
use Raphp\Error\RequestCancelledException;
use Revolt\EventLoop;

$cancel = new DeferredCancellation();
EventLoop::delay(0.3, static fn() => $cancel->cancel());

try {
    $supervisor->call('counter', 'count.to', ['to' => 50], cancellation: $cancel->getCancellation());
} catch (RequestCancelledException $e) {
    echo $e->wireCode(), ': ', $e->getMessage(), "\n";   // E_CANCELLED: the call to count.to was cancelled
}
```

The call throws `RequestCancelledException`, not `Raphp\Async\CancelledException`. The worker is told to stop: the
method's own `Cancellation` is tripped. A method that never looks at its cancellation runs to the end anyway, but the
caller has already moved on.

`examples/headless-worker` turns Ctrl-C into a cancellation by waiting on `$kernel->awaitStop()` in another fiber.

> **Note:** if you cancel while the call is still waiting for a ready worker, it fails with `E_WORKER_UNAVAILABLE`
> ("no ... worker was ready within 5 seconds"), not with `E_CANCELLED`.

## Timeouts

```php
use Raphp\Error\RequestTimeoutException;

try {
    $supervisor->call('counter', 'count.to', ['to' => 50], timeout: 0.5);
} catch (RequestTimeoutException $e) {
    echo $e->wireCode(), ': ', $e->getMessage(), "\n";   // E_TIMEOUT: the call to count.to timed out after 0.5 seconds
}
```

`timeout` counts from the moment a worker has the call. The wait for a ready worker comes before it and is bounded by
`readyTimeout` instead. On timeout the worker is told to stop, as with a cancellation. `null`, the default, waits
without limit.

## Errors

Every failed call throws a [`RpcException`](../api/Error.md#rpcexception). `$e->wireCode()` gives the code, `$e->getMessage()` the message
and `$e->data` the extra data. The worker's stack trace never crosses to the master.

| Code | Exception | What it means |
|---|---|---|
| `E_APP_...` | `ApplicationException` | your method threw it on purpose |
| `E_METHOD_NOT_FOUND` | `MethodNotFoundException` | the worker has no method with that name |
| `E_INVALID_PARAMS` | `InvalidParamsException` | a parameter is missing, unknown or of the wrong type; `data` names it |
| `E_INTERNAL` | `InternalErrorException` | the method threw another exception (details are in the worker's log), or its result could not be encoded |
| `E_CANCELLED` | `RequestCancelledException` | you cancelled the call |
| `E_TIMEOUT` | `RequestTimeoutException` | `timeout` passed |
| `E_WORKER_CRASHED` | `WorkerCrashedException` | the worker died, or stopped answering pings, while it had the call |
| `E_WORKER_UNAVAILABLE` | `WorkerUnavailableException` | no worker was ready in time, the worker is degraded, the supervisor is stopping, or too many calls are queued |
| `E_PAYLOAD_TOO_LARGE` | `PayloadTooLargeException` | the call or its result is over 8 MiB |
| `E_PROTOCOL` | `ProtocolException` | the other side broke the protocol |

All of them live in `Raphp\Error`. Catch the specific class when you handle one case, and `RpcException` for the rest:

```php
use Raphp\Error\ApplicationException;
use Raphp\Error\RpcException;

try {
    $supervisor->call('counter', 'count.to', ['to' => 'three']);
} catch (ApplicationException $e) {
    echo "our own error: {$e->wireCode()}\n";
} catch (RpcException $e) {
    echo "{$e->wireCode()}: {$e->getMessage()} ", json_encode($e->data), "\n";
    // E_INVALID_PARAMS: "to" must be of type int {"param":"to"}
}
```

See [errors](errors.md) for how these errors fit with the rest of the application.

## When a worker crashes

Every call in flight on that worker fails at once with `WorkerCrashedException`. When the process ends, the message
is "the peer closed the connection"; when it stops answering pings, it is "the peer sent nothing for 3 ping
intervals". Then:

1. The supervisor logs `a worker ended without being asked to` and a `crashed` worker event, whose `detail` says
   how it ended, such as `exited with code 1 (the connection was lost)`. It restarts the worker after a short delay
   (0.1 seconds the first time, doubling after each crash).
2. Your next call waits for the new process, up to `readyTimeout`, and then goes through.
3. After too many crashes in a row the worker is **degraded**: it is not restarted, and calls fail at once with
   `E_WORKER_UNAVAILABLE`. See [pools, restarts and recycling](worker-pools.md#restarts).

```php
use Raphp\Error\WorkerCrashedException;

$before = $supervisor->call('counter', 'count.pid');
try {
    $supervisor->call('counter', 'count.crash');      // the worker calls exit(1)
} catch (WorkerCrashedException $e) {
    echo $e->wireCode(), ': ', $e->getMessage(), "\n";   // E_WORKER_CRASHED: the peer closed the connection
}
$after = $supervisor->call('counter', 'count.pid');   // waits for the new process
echo $before === $after ? "same worker\n" : "a new worker answers\n";   // a new worker answers
```

The crashed call may or may not have done its work. The supervisor **never repeats a call**: whether to try again is
your decision.

### Idempotent methods

`#[Idempotent]` marks a method as safe to call twice, as on `count.pid` above. Through the supervisor it has **no
effect** today: `Supervisor::call()` does not read it and never retries. It only tells readers of your code that a
retry is safe. To retry, catch `WorkerCrashedException` and call again yourself, only for methods you know are safe to
repeat.

Next: [pools, restarts and recycling](worker-pools.md).
