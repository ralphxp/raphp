# `Raphp\Async`

Generated from the code; do not edit by hand ([index](README.md)).

## BackgroundTasks

`final class Raphp\Async\BackgroundTasks`

Runs fire-and-forget work concurrently and supervises it (FRAMEWORK 4.7).

A task that fails is logged (PSR-3, level error) with its name and exception. It is never
swallowed silently, it never crashes the process, and it can never raise Amp's
`UnhandledFutureError`, because the task's own future is always handled here.

Tasks receive a `Cancellation`. `self::cancelAll()` trips it, and a task that
ends because of that is logged at debug level, not as a failure. A `CancelledException` from
anything else (the task's own timeout, say) is a failure. A task may return a `Future`; the
task then lasts until that future is done and its failure is logged like any other.

### BackgroundTasks::__construct()

```php
public function __construct(private readonly Psr\Log\LoggerInterface $logger)
```

### BackgroundTasks::run()

```php
public function run(Closure $task, string $name = 'task'): void
```

Queues the task to start in its own Fiber on the next event-loop tick, and returns at
once. This method never throws, whatever the task does.

- `@param` Closure(Cancellation): mixed $task
- `@param` string $name how the task is named in the log

### BackgroundTasks::count()

```php
public function count(): int
```

How many tasks are still running.

### BackgroundTasks::awaitAll()

```php
public function awaitAll(?Amp\Cancellation $cancellation = NULL): void
```

Suspends the current Fiber until every running task has finished, including tasks started
while it waits. It never throws because of a task: task failures are logged.

- `@throws` CancelledException when the given cancellation is tripped first

### BackgroundTasks::cancelAll()

```php
public function cancelAll(): void
```

Trips the cancellation of every task started so far. Tasks started afterwards get a fresh
one.
