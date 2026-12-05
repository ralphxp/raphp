# `Raphp\Supervisor`

Generated from the code; do not edit by hand ([index](README.md)).

## Lease

`final class Raphp\Supervisor\Lease`

One member of a pool, held for one caller's run of calls (plan P11.2, D102): a database transaction must reach the
same connection from `BEGIN` to `COMMIT`. Taken with `Supervisor::lease()`; while it is held, no other call is
routed to that member, and a drain, a recycling or a stop waits for it to end.

Give it back with `self::release()` (a `finally`), or let it go: it is given back when it is destroyed. If the
process ends while it is held, its calls fail with `WorkerUnavailableException` from then on; a new process does not
take its place in the lease.

### Lease::__destruct()

```php
public function __destruct()
```

### Lease::worker()

```php
public function worker(): string
```

The member held, such as `db-2`.

### Lease::call()

```php
public function call(
    string $method,
    array $params = [],
    ?float $timeout = NULL,
    ?Closure $onProgress = NULL,
    ?Raphp\Async\Cancellation $cancellation = NULL,
): mixed
```

Calls a method on the held member, as `Supervisor::call()` does on any.

- `@param` array<array-key, mixed> $params
- `@param` (Closure(array<array-key, mixed>, string): void)|null $onProgress
- `@throws` RpcException when the call fails; `WorkerUnavailableException` once the lease is released or its process has ended

### Lease::release()

```php
public function release(): void
```

Gives the member back to the pool. Calling it again does nothing.

## RecyclePolicy

`final readonly class Raphp\Supervisor\RecyclePolicy`

When a healthy worker is replaced on purpose, to keep a slow leak from growing (FRAMEWORK 4.6).
After `maxCalls` calls, or when its memory use passes `maxMemoryBytes`, the worker stops taking new
calls, the ones in flight finish (for at most `drainTimeout` seconds), it is stopped gracefully and
a new one starts at once. Nothing is recycled unless a limit is set.

### RecyclePolicy::__construct()

```php
public function __construct(
    public ?int $maxCalls = NULL,
    public ?int $maxMemoryBytes = NULL,
    public float $drainTimeout = 30.0,
)
```

- `@param` int|null $maxCalls calls after which a worker is replaced
- `@param` int|null $maxMemoryBytes resident memory of the worker process above which it is replaced
- `@param` float $drainTimeout seconds the in-flight calls are given to finish
- `@throws` InvalidArgumentException when a limit is set and is not above 0

## RestartPolicy

`final readonly class Raphp\Supervisor\RestartPolicy`

What happens after a worker crashes (FRAMEWORK 5.4). It restarts after a wait that doubles with
each crash, from `initialDelay` up to `maxDelay`. If it crashes more than `maxRestarts` times
within `window` seconds it is marked degraded and left alone. The defaults are my numbers
(100 ms to 10 s, 5 crashes in 60 s), not measured ones.

### RestartPolicy::__construct()

```php
public function __construct(
    public float $initialDelay = 0.1,
    public float $maxDelay = 10.0,
    public int $maxRestarts = 5,
    public float $window = 60.0,
)
```

- `@param` float $initialDelay seconds before the first restart
- `@param` float $maxDelay the longest wait between restarts
- `@param` int $maxRestarts crashes allowed within the window; one more makes the worker degraded
- `@param` float $window seconds over which crashes are counted
- `@throws` InvalidArgumentException when a value makes no sense

### RestartPolicy::delayAfter()

```php
public function delayAfter(int $crashesInWindow): float
```

The wait before the restart that follows the given number of crashes within the window.

## Routing

`enum Raphp\Supervisor\Routing`: `string`

How calls are spread over the members of a pool (FRAMEWORK 5.2).

Cases:

- `RoundRobin = 'round-robin'`: One member after the other, skipping any that are not ready.
- `LeastBusy = 'least-busy'`: The ready member with the fewest calls in flight.

## Supervisor

`final class Raphp\Supervisor\Supervisor`

Starts the declared workers, keeps them alive, and sends calls to them (FRAMEWORK 5.2 to 5.5).

- **Pools.** A name is one process or a pool of several, and calls are spread by the definition's
  `Routing`. Only a worker in the `ready` state is given a call.
- **When no member is ready,** a call waits up to the definition's ready timeout and then fails with
  `E_WORKER_UNAVAILABLE`. If every member is degraded it fails at once: no restart is coming.
- **Crashes.** The calls in flight on a worker that dies fail with `E_WORKER_CRASHED` (the connection
  sees to that). Whether to repeat one is the caller's decision. The worker is restarted after a
  growing wait, until it crashes too often (`RestartPolicy`).
- **Recycling.** A worker is replaced on purpose after so many calls or when it grows too large
  (`RecyclePolicy`), after the calls in flight have finished.
- **Stopping.** `self::stop()` is the same orderly sequence for every worker: no new calls, the
  calls in flight finish, `bye`, a grace period, SIGTERM, SIGKILL.
- **Events.** Everything above is reported to the PSR-14 dispatcher as a `WorkerEvent`. A listener
  that throws is logged and does not disturb the supervision.

### Supervisor::__construct()

```php
public function __construct(
    private readonly Raphp\Process\ProcessSpawner $spawner,
    private readonly Psr\Log\LoggerInterface $logger,
    private readonly ?Psr\EventDispatcher\EventDispatcherInterface $events = NULL,
    private readonly Raphp\Ipc\Codec\Codec $codec = new \Raphp\Ipc\Codec\JsonLineCodec(),
    private readonly Raphp\Ipc\Message\EnvelopeReader $reader = new \Raphp\Ipc\Message\EnvelopeReader(),
    private readonly Raphp\Supervisor\Internal\ProcessMemory $memory = new \Raphp\Supervisor\Internal\ProcessMemory(),
)
```

### Supervisor::register()

```php
public function register(Raphp\Supervisor\WorkerDefinition $definition): void
```

Declares a worker. Do it before `self::start()`.

- `@throws` LogicException when supervision has started or the name is taken

### Supervisor::start()

```php
public function start(): void
```

Starts every declared worker. Returns at once; use `self::awaitReady()` to wait for them.

- `@throws` LogicException when called twice

### Supervisor::awaitReady()

```php
public function awaitReady(string $worker, ?Raphp\Async\Cancellation $cancellation = NULL): void
```

Waits until every member of the worker is ready.

- `@throws` WorkerUnavailableException when a member is degraded, or the supervisor is stopping
- `@throws` CancelledException

### Supervisor::call()

```php
public function call(
    string $worker,
    string $method,
    array $params = [],
    ?float $timeout = NULL,
    ?Closure $onProgress = NULL,
    ?Raphp\Async\Cancellation $cancellation = NULL,
): mixed
```

Calls a method on one member of the worker's pool and waits for the result.

- `@param` array<array-key, mixed> $params
- `@param` float|null $timeout seconds to wait for the answer once a member has the call; null waits without limit
- `@param` (Closure(array<array-key, mixed>, string): void)|null $onProgress
- `@throws` RpcException when the call fails, including `E_WORKER_UNAVAILABLE` when no member is ready in time
- `@throws` InvalidArgumentException when no worker has that name

### Supervisor::lease()

```php
public function lease(string $worker, ?float $timeout = NULL, ?Raphp\Async\Cancellation $cancellation = NULL): Raphp\Supervisor\Lease
```

Holds one member of the pool for a run of calls that must reach the same process (a transaction): waits for a
ready member with no call in flight, then routes nothing else to it until the lease is released.

- `@param` float|null $timeout seconds to wait for a free member; null for the definition's `readyTimeout`
- `@throws` WorkerUnavailableException when no member is free in time, or the pool is stopping or degraded
- `@throws` InvalidArgumentException when no worker has that name

### Supervisor::stop()

```php
public function stop(float $grace = 5.0): void
```

Stops every worker in order and waits until they have ended: no new calls, the calls in flight
finish (for up to `$grace` seconds), `bye`, then up to `$grace` seconds to end, then SIGTERM
and SIGKILL (the definition says how long after SIGTERM).

### Supervisor::states()

```php
public function states(): array
```

The state of every member, by worker name and member name.

- `@return` array<string, array<string, WorkerState>>

### Supervisor::pids()

```php
public function pids(string $worker): array
```

The process ids of the members that are running, by member name.

- `@return` array<string, int>

## WorkerDefinition

`final readonly class Raphp\Supervisor\WorkerDefinition`

One logical worker: a name, how to start it, and how it is supervised (FRAMEWORK 5.2). A pool of
N is N separate processes behind the one name; with more than one, the members are named
`<name>-1`, `<name>-2` and so on.

Constants:

- `MAX_POOL = 256`

### WorkerDefinition::__construct()

```php
public function __construct(
    public string $name,
    public array $command,
    public int $pool = 1,
    public Raphp\Supervisor\Routing $routing = \Raphp\Supervisor\Routing::RoundRobin,
    public Raphp\Supervisor\RestartPolicy $restart = new \Raphp\Supervisor\RestartPolicy(),
    public Raphp\Supervisor\RecyclePolicy $recycle = new \Raphp\Supervisor\RecyclePolicy(),
    public Raphp\Rpc\RpcPeerOptions $rpc = new \Raphp\Rpc\RpcPeerOptions(pingInterval: 2.0),
    public Raphp\Rpc\RpcHandler $handler = new \Raphp\Rpc\HandlerRegistry(),
    public array $environment = [],
    public ?string $cwd = NULL,
    public array $extraArguments = [],
    public array $inherit = [],
    public bool $armDeathSignal = true,
    public float $handshakeTimeout = 10.0,
    public float $readyTimeout = 5.0,
    public float $shutdownGrace = 5.0,
    public float $terminateGrace = 2.0,
)
```

- `@param` list<string> $command the program and its fixed arguments (see `\Raphp\Process\SelfCommand`)
- `@param` int $pool how many processes
- `@param` RpcPeerOptions $rpc limits of each connection; the heartbeat is on by default (2 s, three misses)
- `@param` RpcHandler $handler answers the calls a worker makes to the master
- `@param` array<string, string> $environment added to the environment of each process
- `@param` list<string> $extraArguments appended to each process's command line
- `@param` array<int, resource> $inherit more descriptors each process gets, by number (4 and up), such as a shared listening socket (P10.5)
- `@param` float $handshakeTimeout seconds a new process has to say hello
- `@param` float $readyTimeout seconds a call waits for a ready member before it fails with `E_WORKER_UNAVAILABLE`
- `@param` float $shutdownGrace seconds a worker has to end after `bye` (when no other time is given to stop) before SIGTERM
- `@param` float $terminateGrace seconds a worker has to end after SIGTERM before SIGKILL
- `@throws` InvalidArgumentException when a value is not usable

### WorkerDefinition::memberName()

```php
public function memberName(int $index): string
```

The name of one member of the pool, counting from 1.

## WorkerEvent

`final readonly class Raphp\Supervisor\WorkerEvent`

A PSR-14 event: something happened to a supervised worker. The application listens for these,
for example to show an error when a worker is `degraded` (FRAMEWORK 5.4).

### WorkerEvent::__construct()

```php
public function __construct(
    public Raphp\Supervisor\WorkerEventType $type,
    public string $worker,
    public string $member,
    public ?int $pid = NULL,
    public string $detail = '',
    public ?float $delay = NULL,
)
```

## WorkerEventType

`enum Raphp\Supervisor\WorkerEventType`: `string`

What happened to a worker, as reported in a `WorkerEvent`.

Cases:

- `Started = 'started'`: The process was started.
- `Ready = 'ready'`: The handshake is done: the worker takes calls.
- `Crashed = 'crashed'`: The process ended without being asked to, or never became ready.
- `Restarting = 'restarting'`: A restart is scheduled after a crash; `delay` says in how many seconds.
- `Degraded = 'degraded'`: Too many crashes in too short a time: the worker is not restarted any more.
- `Recycled = 'recycled'`: The worker was replaced on purpose (after so many calls, or because of its memory); `detail` says why.
- `Draining = 'draining'`: A graceful stop asked the worker to end: no new calls, in-flight calls finished, `bye` sent.
- `Terminating = 'terminating'`: The worker did not end in time and was sent SIGTERM.
- `Killing = 'killing'`: The worker did not end after SIGTERM and was sent SIGKILL.
- `Exited = 'exited'`: The worker was stopped on purpose and has ended.

## WorkerState

`enum Raphp\Supervisor\WorkerState`: `string`

Where a supervised worker is in its life (FRAMEWORK 5.3).

`starting` and `handshaking` come first, then `ready`, the only state in which calls are routed
to it. `draining` means no new calls while the ones in flight finish, before a recycle or a stop.
`crashed` waits for a restart. `exited` is a worker that was stopped on purpose, `degraded` one
that crashed too often and is not restarted any more.

Cases:

- `Starting = 'starting'`
- `Handshaking = 'handshaking'`
- `Ready = 'ready'`
- `Draining = 'draining'`
- `Crashed = 'crashed'`
- `Exited = 'exited'`
- `Degraded = 'degraded'`
