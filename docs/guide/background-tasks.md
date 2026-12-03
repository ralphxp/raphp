# Background Tasks

`Raphp\Async\BackgroundTasks` runs work you start and do not wait for: a poller, a cache warm-up, sending a mail after
a request. It makes sure a failure is logged, never lost, and never crashes the process, and it lets you stop all tasks
at shutdown.

## Introduction

With plain Amp, `async(...)` without `await()` is risky: if the task fails, Amp raises an `UnhandledFutureError` that
ends your program. `BackgroundTasks` handles every task's result for you.

## Starting tasks

```php
<?php

declare(strict_types=1);

use Raphp\Async\Cancellation;
use Raphp\Async\BackgroundTasks;
use Raphp\Core\Kernel;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use function Raphp\Async\delay;

require __DIR__ . '/../../vendor/autoload.php';

$logger = (new LoggerFactory())->create(LogLevel::Debug, channel: 'app');
$kernel = new Kernel($logger);
$tasks = new BackgroundTasks($logger);

$kernel->onShutdown(static function () use ($tasks): void {
    $tasks->cancelAll();
    $tasks->awaitAll();
}, 'tasks');

exit($kernel->run(static function (Kernel $kernel) use ($tasks): void {
    $tasks->run(static function (Cancellation $cancellation): void {
        while (true) {
            delay(0.2, cancellation: $cancellation);   // ends with CancelledException at cancelAll()
            echo "polling\n";
        }
    }, 'poller');
    $tasks->run(static fn() => throw new RuntimeException('feed is down'), 'feed');

    echo "running: {$tasks->count()}\n";
    delay(0.5);
    $kernel->stop();
}));
```

This printed `running: 2` and two `polling` lines on stdout, and logged on stderr:

```
app.ERROR: background task failed {"task":"feed","exception":"[object] (RuntimeException(code: 0): feed is down ...
app.DEBUG: background task cancelled {"task":"poller"}
```

The exit code was 0.

- [`BackgroundTasks::run()`](../api/Async.md#backgroundtasksrun) returns at once and **never throws**. The task starts in its own fiber on the next turn of the
  loop.
- The task is a closure that receives a `Cancellation`. Pass it to whatever waits (`delay()`, streams, HTTP requests)
  so the task can be stopped.
- The name appears in the log. Give each task one.
- `count()` tells how many tasks are still running.

## What happens when a task fails

A task that throws is logged at **error** level with its name and the exception. It does not stop the program, does
not affect other tasks, and does not change the exit code. If the failure matters to the rest of your application,
catch it inside the task and act on it there.

A task may return an Amp `Future`. It then counts as running until that future is done, and the future's failure is
logged the same way.

## Cancelling tasks

`cancelAll()` trips the cancellation of every task started so far. Tasks started afterwards get a fresh one.

A task that ends with `CancelledException` because of `cancelAll()` is logged at **debug** level, not as a failure. A
`CancelledException` from anything else, such as the task's own timeout, is a failure.

There is no way to cancel one task alone through `BackgroundTasks`. For that, give the task its own
`DeferredCancellation` and watch both, with `Raphp\Async\CompositeCancellation`.

## Shutdown

`awaitAll()` waits until every task has finished, including tasks started while it waits. It never throws because of
a task. Give it a `Cancellation` if it must not wait for ever:

```php
$kernel->onShutdown(static function () use ($tasks): void {
    $tasks->cancelAll();
    $tasks->awaitAll();
}, 'tasks');
```

Cancel first, then wait: a task that loops for ever stops only when it is cancelled. The hook runs within the
kernel's shutdown time budget (5 seconds by default), so a task that ignores its cancellation holds up shutdown until
the budget runs out. See [lifecycle](lifecycle.md).
