# Masters and Workers

A Raphp application is one **master** process and some **worker** processes. This page explains the idea: why work goes to separate processes, what the supervisor does, and how the processes talk. The how-to is in [Defining Workers](workers.md), [Calling Workers](calling-workers.md), [Pools, Restarts and Recycling](worker-pools.md) and [Limits and Large Payloads](large-payloads.md).

## Why separate processes

The master runs one [event loop](event-loop.md). It serves every HTTP request, WebSocket connection and window event, so it must never wait for long. Some work cannot avoid it: a big computation, `password_hash()`, a library that blocks, image or archive work. Some work is risky: a native extension that may crash, a parser fed untrusted input, code that leaks memory.

That work goes to a worker: an ordinary PHP process with its own loop and its own memory.

- **The master stays responsive.** It sends a call and suspends only the fiber that waits for the answer. Everything else keeps running.
- **Work runs in parallel.** A pool of four workers uses four CPU cores; one PHP process uses one.
- **A crash stays contained.** If a worker dies, even from a segfault or SIGKILL, the calls it was handling fail with an error, the supervisor starts a new worker, and the master carries on.

```
                ┌─────────────── master ───────────────┐
  HTTP, window, │ Kernel · event loop · your handlers  │
  timers ──────►│              Supervisor              │
                └───────┬───────────────────┬──────────┘
          socket, JSON  │                   │  one socket per worker
                        ▼                   ▼
                ┌── worker primes-1 ─┐ ┌── worker primes-2 ─┐
                │ WorkerRuntime      │ │ WorkerRuntime      │
                │ #[RpcMethod]s      │ │ #[RpcMethod]s      │
                └────────────────────┘ └────────────────────┘
```

## One program, two roles

The master and its workers are usually the same program. The supervisor starts a worker by running the program again with `--role=worker --name=<name> --parent-pid=<pid>` added to its command line. The entry script checks for that first:

```php
if (WorkerArguments::isWorker($argv ?? [])) {
    require __DIR__ . '/worker.php'; // exits

    exit(1);
}

// ... the master
```

The master registers **its own entry script** as the worker's command, and the entry script `require`s `worker.php` when it finds it is a worker, as above:

```php
$phar = Phar::running(false); // non-empty when this runs packed
$supervisor->register(new WorkerDefinition('primes', (new SelfCommand())->resolve($phar !== '' ? $phar : __FILE__)));
```

`SelfCommand::resolve()` gives the command for "this program again": `php main.php` from the repository, `php app.phar` from a phar, or the executable alone from a single executable. So the same code works however the application is [deployed](deployment.md). Registering `worker.php` as a command of its own works from the repository, but not once the application is packed: a package has only one way in.

A worker's side is small: it lists the classes whose `#[RpcMethod]` methods the master may call, and hands them to `WorkerRuntime::run()`, which serves calls until the master is done with it.

## What the supervisor does

`Raphp\Supervisor\Supervisor` lives in the master. You declare each worker with a `WorkerDefinition` (a name, a command, a pool size, a restart policy), then:

```php
$supervisor->register(new WorkerDefinition('primes', (new SelfCommand())->resolve($phar !== '' ? $phar : __FILE__), pool: 2));
$kernel->onShutdown(static fn() => $supervisor->stop(), 'workers');

// inside Kernel::run():
$supervisor->start();                                    // launch every worker
$result = $supervisor->call('primes', 'primes.count', ['limit' => 1_000_000]);
```

Through a worker's life, the supervisor:

1. **Starts** it, with the socket on descriptor 3, `/dev/null` as stdin, and its stdout and stderr read into the master's log.
2. **Waits until it is ready**: the worker says `hello`, and only then gets calls. A call sent before that waits for a ready worker (5 seconds by default).
3. **Watches it.** It pings a silent worker every 2 seconds; three missed answers count as a crash, as does the process ending.
4. **Restarts** a crashed worker after a wait that doubles with each crash (0.1 s, then 0.2 s, ... up to 10 s). More than five crashes within a minute and the worker is **degraded**: no more restarts, and calls to it fail at once.
5. **Recycles** it, if you ask: a worker that has served so many calls, or grown too large, is replaced after its calls in flight finish.
6. **Stops** it in order when the master ends: no new calls, the calls in flight finish, `bye`, a grace period, then SIGTERM and SIGKILL.

Every step is reported as a `WorkerEvent` (`started`, `ready`, `crashed`, `restarting`, `degraded`, ...) and logged.

A worker also guards itself: it ignores Ctrl-C (the master decides when it ends), and it ends if its master dies, even by SIGKILL.

## How they talk

Each worker has one Unix socket to the master. Messages are JSON objects, one per line, at most 8 MiB each:

```json
{"id":17,"kind":"req","method":"primes.count","params":{"limit":1000000}}
{"kind":"evt","ref":17,"method":"progress","params":{"done":40,"total":100}}
{"id":17,"kind":"res","result":{"limit":1000000,"primes":78498}}
```

A **call** is a request with a method name and named parameters. The worker answers with a result or an error, and may send **progress** events on the way. Many calls can be in flight at once (a worker handles each in its own fiber), so answers may come back in any order.

The caller can **cancel**: a `cancel` message trips the `Cancellation` the worker's method was given, and the caller's `call()` throws at once. A call can also have a **timeout**, which cancels it the same way.

Errors cross as codes, never as stack traces: `E_WORKER_CRASHED`, `E_TIMEOUT`, `E_INVALID_PARAMS`, or your own `E_APP_...` codes. On the master's side each becomes an `RpcException` subclass.

To send more than one message holds, put the bytes in a `Blob`: they travel through shared memory, and the message carries only a reference.

## What it costs

- A call is a round trip over a socket, with JSON both ways: about 0.16 ms for a small call on the benchmark machine ([`BENCHMARKS.md`](../BENCHMARKS.md)), and more for large messages, which also delay the small ones behind them. Send work that is worth it, not every small function.
- Parameters and results are plain data: scalars and arrays. Objects arrive as arrays.
- A worker has its own memory. It does not see the master's objects or variables; send what it needs with the call.
- A call that crashed may or may not have done its work. The supervisor never repeats it for you.

## Next

- [Defining Workers](workers.md): writing a worker and its `#[RpcMethod]` methods.
- [Calling Workers](calling-workers.md): progress, cancellation, timeouts and errors.
- [Pools, Restarts and Recycling](worker-pools.md): pools, restart and recycle policies, worker events.
- [Limits and Large Payloads](large-payloads.md): message limits, queues and blobs.
- The wire format in full: [`FRAMEWORK.md`](../FRAMEWORK.md), section 6.
