# Application Lifecycle

What happens from `php main.php` to the exit code: the entry script, the worker check, building the master, `Kernel::run()`, signals, shutdown hooks and exit codes. A Raphp program is not started once per request: it starts once and serves until it is stopped.

## Introduction

In PHP-FPM, each request starts from nothing and everything is thrown away at the end. A Raphp program is one long-running process. Objects you build at start live until the end, and requests, timers and worker calls all run inside the same event loop. So the lifecycle that matters is the process's: start, run, stop in order.

## 1. The entry script and the worker check

The same entry script starts both the master and its workers. The first thing it does after loading the autoloader is decide which one it is:

```php
require __DIR__ . '/../../vendor/autoload.php';

if (WorkerArguments::isWorker($argv ?? [])) {
    require __DIR__ . '/worker.php'; // exits

    exit(1);
}
```

A worker's command line carries `--role=worker`, `--name=<name>` and `--parent-pid=<pid>`, added by the supervisor. A worker never reaches the master's code below. Its own lifecycle is `WorkerRuntime::run()`: handshake, serve calls, end when the master says `bye` or goes away. See [Masters and Workers](masters-and-workers.md).

## 2. Building the master

Before the event loop runs, the master builds its objects: logger, kernel, supervisor and worker definitions, HTTP server and routes, shutdown hooks. Nothing waits here; it only wires objects together. This is the place to read configuration and small files, because no request is being served yet.

```php
$logger = (new LoggerFactory())->create(LogLevel::Info, channel: 'app');
$kernel = new Kernel($logger);

$kernel->onShutdown(static fn() => $supervisor->stop(), 'workers');
$server->attach($kernel);   // registers the server's own shutdown hook
```

## 3. `Kernel::run()`

```php
exit($kernel->run(static function (Kernel $kernel) use ($supervisor, $server): void {
    $supervisor->start();
    $server->start();

    $kernel->awaitStop();
}));
```

`run()` starts the event loop, installs the SIGINT and SIGTERM handlers, and runs your main closure in a fiber. It returns only when the program is over, with the exit code. Pass that to `exit()`.

The program ends when one of these happens:

- main returns;
- your code calls `$kernel->stop($code)`;
- the process receives SIGINT (Ctrl-C) or SIGTERM;
- main throws, or a callback on the event loop throws (logged as `uncaught exception in the application` or `... in an event-loop callback`).

A server calls `$kernel->awaitStop()` at the end of main: it suspends main until a stop is asked for. `$kernel->isStopping()` tells you whether that has happened.

## 4. Signals

The first SIGINT or SIGTERM logs `received SIGINT, shutting down` and starts the orderly stop. A **second** SIGINT or SIGTERM while the shutdown hooks run does not wait for them: the process ends at once with that signal's code.

```
[...] app.NOTICE: received SIGINT, shutting down
[...] app.INFO: stop the server
[...] app.INFO: flush the cache: this takes 3 seconds
[...] app.WARNING: received SIGINT again while shutting down, ending now
```

Ctrl-C in a terminal reaches every process of the group, workers included. Workers ignore SIGINT on purpose: the master ends them in order through its shutdown hook. If the master is killed outright, its workers end too (they see their socket close, and Linux sends them SIGTERM when their parent dies).

## 5. Shutdown hooks

`$kernel->onShutdown($closure, 'name')` registers work for the end. Hooks run one at a time, **last registered first**, so what you set up later is taken down earlier. Each hook runs in a fiber and may wait (`Raphp\Async\delay()`, a network call, `$supervisor->stop()`).

All hooks together share one time budget: 5 seconds by default, set with `new Kernel($logger, shutdownTimeout: ...)`.

```php
<?php

declare(strict_types=1);

use Raphp\Core\Kernel;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;

use function Raphp\Async\delay;

require __DIR__ . '/../../vendor/autoload.php';

$logger = (new LoggerFactory())->create(LogLevel::Info, channel: 'app');
$kernel = new Kernel($logger, shutdownTimeout: 1.0);   // all hooks together: 1 second

$kernel->onShutdown(static fn() => $logger->info('close the database'), 'database');
$kernel->onShutdown(static function () use ($logger): void {
    $logger->info('flush the cache: this takes 3 seconds');
    delay(3.0);
}, 'cache');
$kernel->onShutdown(static fn() => $logger->info('stop the server'), 'server');

exit($kernel->run(static function (Kernel $kernel): void {
    $kernel->awaitStop();
}));
```

Sent SIGTERM, it prints:

```
[...] app.NOTICE: received SIGTERM, shutting down
[...] app.INFO: stop the server
[...] app.INFO: flush the cache: this takes 3 seconds
[...] app.ERROR: shutdown hook did not finish in time and was abandoned {"hook":"cache"}
[...] app.ERROR: shutdown hook skipped, the time budget is used up {"hook":"database"}
```

What to know:

- `server` ran first: it was registered last.
- A hook that throws is logged (`shutdown hook failed`), and the next hooks still run.
- A hook that runs past the budget is abandoned. **Every hook after it is skipped**, because no time is left. Here `database` never ran.
- A failed, abandoned or skipped hook turns an exit code of 0 into 1. A signal's code (130, 143) or your own `stop()` code is kept.

> **Warning:** `$supervisor->stop()` gives calls in flight up to 5 seconds, then 5 more to exit after `bye`. That alone can use the kernel's whole default budget. Give the kernel a larger `shutdownTimeout`, or `stop()` a smaller grace, if your workers may be busy at the end.

The order the examples use, registered first to last: workers, then other services, then the server (`$server->attach($kernel)`). At shutdown the server stops accepting and answers the requests in flight first, and the workers those requests were waiting on are stopped last.

## 6. Exit codes

| What ended the program | Exit code |
|---|---|
| main returned, or `stop()` with no code | 0 (`Kernel::EXIT_OK`) |
| `stop($code)` | `$code` |
| main threw, or an event-loop callback threw | 1 (`Kernel::EXIT_ERROR`) |
| SIGINT | 130 (`Kernel::EXIT_SIGINT`) |
| SIGTERM | 143 (`Kernel::EXIT_SIGTERM`) |
| a shutdown hook failed or ran out of time, after an otherwise clean end | 1 |

The first reason to stop decides the code. Calling `stop(3)` and then returning from main exits with 3. A worker's exit codes are listed in [Defining Workers](workers.md).

## See also

- [`Kernel`](../api/Core.md#kernel) in the API reference.
- [The Event Loop](event-loop.md): what runs inside `run()`.
- [Background Tasks](background-tasks.md): stopping work you started and did not wait for.
