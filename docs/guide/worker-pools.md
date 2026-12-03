# Pools, Restarts and Recycling

The supervisor keeps your workers alive. This page shows how to run several processes behind one name, what happens
after a crash, how to replace a worker that leaks, how to watch all of it, and how workers stop. All of it is set on
the `WorkerDefinition`.

## Running a pool

```php
use Raphp\Supervisor\RecyclePolicy;
use Raphp\Supervisor\Routing;
use Raphp\Supervisor\WorkerDefinition;

$supervisor->register(new WorkerDefinition('pool', $command, pool: 2, routing: Routing::LeastBusy));
```

`pool` is how many processes share the name, from 1 to 256. The members are named `pool-1`, `pool-2`, and so on. You
still call the name (`$supervisor->call('pool', ...)`); the supervisor picks a member.

`routing` decides which one:

| Value | Picks |
|---|---|
| `Routing::RoundRobin` (default) | the next member in turn, skipping any that is not ready |
| `Routing::LeastBusy` | the ready member with the fewest calls in flight |

Only a member in the `ready` state gets calls. `$supervisor->pids('pool')` gives the process id of each running member,
and `$supervisor->states()` the `WorkerState` of every member of every worker.

> **Note:** a pool helps only when the work can run side by side in separate processes. One worker process already
> serves several calls at once, as long as its methods wait (on I/O, `delay()`) instead of computing.

## Limiting calls in flight

Each member's connection has two limits, set through the definition's `rpc` options:

```php
use Raphp\Rpc\RpcPeerOptions;

$supervisor->register(new WorkerDefinition('tight', $command, rpc: new RpcPeerOptions(maxInFlight: 1, maxQueuedCalls: 1, pingInterval: 2.0)));
```

- `maxInFlight` (default 64): calls sent to one member and not yet answered. One more waits for a free slot.
- `maxQueuedCalls` (default 1024): calls waiting for a slot. One more fails at once with `E_WORKER_UNAVAILABLE`
  ("too many calls are waiting for a free slot").

With the definition above, three calls at once: one runs, one waits for it, the third fails at once.

> **Warning:** always pass `pingInterval: 2.0` when you give your own `rpc` options. Without it the heartbeat is off and
> a hung worker is never noticed. See [limits and large payloads](large-payloads.md#the-heartbeat).

## Restarts

When a worker ends without being asked to, the supervisor starts it again after a delay. [`RestartPolicy`](../api/Supervisor.md#restartpolicy) sets the
delays and how many crashes are tolerated:

```php
use Raphp\Supervisor\RestartPolicy;

$supervisor->register(new WorkerDefinition('w', $command, restart: new RestartPolicy(initialDelay: 0.2, maxRestarts: 2)));
```

| Argument | Default | Meaning |
|---|---|---|
| `initialDelay` | 0.1 | seconds before the first restart |
| `maxDelay` | 10.0 | the longest delay; the delay doubles after each crash up to this |
| `maxRestarts` | 5 | crashes allowed within the window |
| `window` | 60.0 | seconds over which crashes are counted |

With the policy above, a worker that crashed three times in a minute gave these events:

```
w crashed    exited with code 9 (the connection was lost)
w restarting delay 0.2  crash 1 of 2 allowed in 60 seconds
w crashed    exited with code 9 (the connection was lost)
w restarting delay 0.4  crash 2 of 2 allowed in 60 seconds
w crashed    exited with code 9 (the connection was lost)
w degraded   3 crashes within 60 seconds
```

One crash more than `maxRestarts` makes the worker **degraded**. It is not restarted any more, calls to it fail at
once with `E_WORKER_UNAVAILABLE` ("the worker "w" is degraded: it crashed too often and is not restarted"), and
`awaitReady()` throws. Nothing brings a degraded worker back except restarting the master, so listen for the
`degraded` event and tell the user.

A worker that cannot be started at all, or that does not finish its handshake in time, counts as a crash too.

### The handshake timeout

`handshakeTimeout` (default 10 seconds) is how long a new process has to connect and say hello. A worker whose entry
script does slow work before `WorkerRuntime::run()` fails this check and is restarted. Keep slow setup after the
handshake, or raise the timeout:

```php
$supervisor->register(new WorkerDefinition('slow', $command, handshakeTimeout: 30.0));
```

## Recycling

To keep a slow leak from growing, a healthy worker can be replaced on purpose. [`RecyclePolicy`](../api/Supervisor.md#recyclepolicy) is off unless you set a
limit:

```php
$supervisor->register(new WorkerDefinition('pool', $command, pool: 2, routing: Routing::LeastBusy, recycle: new RecyclePolicy(maxCalls: 3)));
$supervisor->register(new WorkerDefinition('memw', $command, recycle: new RecyclePolicy(maxMemoryBytes: 60 << 20)));
```

| Argument | Default | Meaning |
|---|---|---|
| `maxCalls` | null | replace the worker after this many calls |
| `maxMemoryBytes` | null | replace it when its resident memory (RSS) is above this |
| `drainTimeout` | 30.0 | seconds the calls in flight get to finish |

Both limits are checked **when a call finishes**. The memory is read at most once a second. A worker that grows while
it takes no calls is not replaced.

When a limit is passed, the worker stops taking new calls, its calls in flight finish (for up to `drainTimeout`), it is
asked to end, and a new process starts. Calls made meanwhile go to another ready member, or wait for the new one. The
`recycled` event says why: `3 calls served`, or `using 81010688 bytes of memory`.

## Worker events

Everything that happens to a worker is reported as a `Raphp\Supervisor\WorkerEvent` to the PSR-14 dispatcher you give
the supervisor as its third argument. From `examples/headless-worker/src/ConsoleEvents.php`:

```php
use Psr\EventDispatcher\EventDispatcherInterface;
use Raphp\Supervisor\WorkerEvent;

final readonly class ConsoleEvents implements EventDispatcherInterface
{
    /**
     * @param resource $output
     */
    public function __construct(private mixed $output) {}

    public function dispatch(object $event): object
    {
        if ($event instanceof WorkerEvent) {
            $pid = $event->pid === null ? '' : " pid {$event->pid}";
            $delay = $event->delay === null ? '' : sprintf(' in %.1f s', $event->delay);
            $detail = $event->detail === '' ? '' : " ({$event->detail})";
            fwrite($this->output, "  [supervisor] {$event->member}: {$event->type->value}{$pid}{$delay}{$detail}\n");
        }

        return $event;
    }
}
```

```php
$supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), $logger), $logger, new ConsoleEvents(STDOUT));
```

An event has `type` (a `WorkerEventType`), `worker` (the definition's name), `member` (`pool-2`), `pid`, `detail` and,
for a restart, `delay`. The types are `started`, `ready`, `crashed`, `restarting`, `degraded`, `recycled`, `draining`,
`terminating`, `killing` and `exited`. Any PSR-14 dispatcher works. Every event is also logged at
`info` level, with or without a dispatcher. A listener that throws is logged and does not disturb the supervisor.

## Stopping

[`Supervisor::stop()`](../api/Supervisor.md#supervisorstop) ends every worker, all at once, and returns when they are gone:

1. No new calls. A call made now fails with `E_WORKER_UNAVAILABLE` ("the worker "w" is shutting down").
2. The calls in flight get up to `$grace` seconds (default 5) to finish. Those still running then fail with
   `E_WORKER_UNAVAILABLE`.
3. The worker is asked to end, and has `$grace` seconds more to exit.
4. Then SIGTERM, and after the definition's `terminateGrace` (default 2 seconds) SIGKILL.

Register it as a shutdown hook of the kernel, so Ctrl-C and SIGTERM stop workers in order:

```php
$kernel->onShutdown(static fn() => $supervisor->stop(), 'workers');
```

> **Warning:** the kernel gives all shutdown hooks together 5 seconds by default, and `stop()` can take longer when a
> worker is slow to finish. Pass a smaller grace, or a larger `shutdownTimeout` to the `Kernel`. See
> [lifecycle](lifecycle.md).

If the master dies without stopping its workers, even by SIGKILL, they end too: each one sees its connection close,
and Linux sends it SIGTERM when its parent dies.
