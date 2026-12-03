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
public function awaitAll(?Raphp\Async\Cancellation $cancellation = NULL): void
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

## Cancellation

`interface Raphp\Async\Cancellation` extends `Amp\Cancellation`

A request to stop waiting, given to any operation that may wait (plan P10.2).

Callbacks run from the event loop, never inside `self::subscribe()`; a callback for a cancellation already
requested is queued at once. The ids subscribe() returns are only meaningful to the same cancellation.

**Bridge (until P10.12):** this interface extends Amp's, so a Raphp cancellation can be handed to the Amp packages
not yet replaced. Removing `extends` is all the bridge's end needs here.

### Cancellation::subscribe()

```php
abstract public function subscribe(Closure $callback): string
```

- `@param` Closure(CancelledException): void $callback run once, from the event loop, when cancellation is requested
- `@return` string an id for `self::unsubscribe()`

### Cancellation::unsubscribe()

```php
abstract public function unsubscribe(string $id): void
```

Forgets a callback. A callback already queued may still run.

### Cancellation::isRequested()

```php
abstract public function isRequested(): bool
```

### Cancellation::throwIfRequested()

```php
abstract public function throwIfRequested(): void
```

- `@throws` CancelledException if cancellation has been requested

## CancelledException

`class Raphp\Async\CancelledException` extends `Amp\CancelledException`

Thrown where an operation was cancelled. Its previous exception says why, when there is a reason: a
`TimeoutException` from a `TimeoutCancellation`, a `SignalException`, or what was given to
`DeferredCancellation::cancel()`.

**Bridge (until P10.12):** extends Amp's, so the Amp packages not yet replaced recognise it. A cancellation Amp makes
itself throws Amp's own exception; the files that call Amp convert it with `Internal\AmpBridge::exception()`.

### CancelledException::__construct()

```php
public function __construct(?Throwable $previous = NULL)
```

## CompositeCancellation

`final class Raphp\Async\CompositeCancellation` implements `Raphp\Async\Cancellation`, `Amp\Cancellation`

Requested as soon as any of the given cancellations is, with that one's exception. It stops listening to the others
then, and when it is destroyed.

### CompositeCancellation::__construct()

```php
public function __construct(Raphp\Async\Cancellation ...$cancellations)
```

An Amp cancellation goes through `Internal\AmpBridge::cancellation()` first, while the bridge lasts.

### CompositeCancellation::__destruct()

```php
public function __destruct()
```

### CompositeCancellation::subscribe()

```php
public function subscribe(Closure $callback): string
```

### CompositeCancellation::unsubscribe()

```php
public function unsubscribe(string $id): void
```

### CompositeCancellation::isRequested()

```php
public function isRequested(): bool
```

### CompositeCancellation::throwIfRequested()

```php
public function throwIfRequested(): void
```

## CompositeException

`final class Raphp\Async\CompositeException` extends `Exception`

Several futures failed where one success was wanted (`awaitAny()`, `awaitAnyN()`). Each failure is kept,
under the key its future had.

### CompositeException::__construct()

```php
public function __construct(private readonly array $reasons)
```

- `@param` array<array-key, Throwable> $reasons

### CompositeException::getReasons()

```php
public function getReasons(): array
```

- `@return` array<array-key, Throwable>

## CompositeLengthException

`final class Raphp\Async\CompositeLengthException` extends `Exception`

Fewer futures were given than the result needs: none to `awaitFirst()`, fewer than N to `awaitAnyN()`.

## DeferredCancellation

`final class Raphp\Async\DeferredCancellation`

A cancellation you request yourself: hand out `self::getCancellation()`, call `self::cancel()` when the
waiting should stop. Destroying it requests cancellation too, so nothing waits forever on a source that is gone.

### DeferredCancellation::__construct()

```php
public function __construct()
```

### DeferredCancellation::__destruct()

```php
public function __destruct()
```

### DeferredCancellation::getCancellation()

```php
public function getCancellation(): Raphp\Async\Cancellation
```

### DeferredCancellation::isCancelled()

```php
public function isCancelled(): bool
```

### DeferredCancellation::cancel()

```php
public function cancel(?Throwable $reason = NULL): void
```

- `@param` ?Throwable $reason becomes the previous exception of the `CancelledException`

## DeferredFuture

`final class Raphp\Async\DeferredFuture`

The completing side of a `Future`: hand out `self::getFuture()`, then call complete() or error() once.

- `@template` T

### DeferredFuture::__construct()

```php
public function __construct()
```

### DeferredFuture::complete()

```php
public function complete(mixed $value = NULL): void
```

- `@param` T $value
- `@throws` \Error if it is already complete

### DeferredFuture::error()

```php
public function error(Throwable $error): void
```

- `@throws` \Error if it is already complete

### DeferredFuture::isComplete()

```php
public function isComplete(): bool
```

### DeferredFuture::getFuture()

```php
public function getFuture(): Raphp\Async\Future
```

- `@return` Future<T>

## Future

`final class Raphp\Async\Future`

A value that will be there later: the result of `async()`, or of a `DeferredFuture`.

`self::await()` suspends the current fiber until the value is there and returns it, or throws the error the
work ended with. A failed future that nobody awaits or subscribes to is reported to the event loop when it is
destroyed (`UnhandledFutureError`); `self::ignore()` says that is intended.

### Future::__construct()

```php
public function __construct(private readonly Raphp\Async\Internal\FutureState $state)
```

- `@param` FutureState<T> $state

### Future::complete()

```php
public static function complete(mixed $value = NULL): Raphp\Async\Future
```

- `@template` V
- `@param` V $value
- `@return` self<V>

### Future::error()

```php
public static function error(Throwable $error): Raphp\Async\Future
```

- `@return` self<never>

### Future::iterate()

```php
public static function iterate(iterable $futures, ?Raphp\Async\Cancellation $cancellation = NULL): Generator
```

Gives the futures back in the order they complete, each under its key. Waiting between two is cancelled by
`$cancellation`; the futures themselves are not. An iterable that is not an array is read whole first.

- `@template` K of array-key
- `@template` V
- `@param` iterable<K, self<V>> $futures
- `@return` Generator<K, self<V>, null, void>

### Future::isComplete()

```php
public function isComplete(): bool
```

### Future::ignore()

```php
public function ignore(): Raphp\Async\Future
```

Says that a failure of this future may go unseen: it is not reported to the event loop.

- `@return` self<T>

### Future::map()

```php
public function map(Closure $map): Raphp\Async\Future
```

A future of `$map($value)` once this one succeeds; a failure passes through unchanged.

- `@template` R
- `@param` Closure(T): R $map
- `@return` self<R>

### Future::catch()

```php
public function catch(Closure $catch): Raphp\Async\Future
```

A future of this one's value, or of `$catch($error)` if this one fails.

- `@template` R
- `@param` Closure(Throwable): R $catch
- `@return` self<R|T>

### Future::finally()

```php
public function finally(Closure $finally): Raphp\Async\Future
```

A future that ends as this one does, after `$finally()` has run (an exception from it replaces the result).

- `@param` Closure(): void $finally
- `@return` self<T>

### Future::await()

```php
public function await(?Raphp\Async\Cancellation $cancellation = NULL): mixed
```

Suspends the current fiber until the value is there, and returns it. Always passes through the event loop once,
even when the future is already complete, so an await is a point where other work can run.

- `@return` T
- `@throws` CancelledException if `$cancellation` is requested first (the work itself goes on)
- `@throws` Throwable the error the work ended with

## NullCancellation

`final class Raphp\Async\NullCancellation` implements `Raphp\Async\Cancellation`, `Amp\Cancellation`

Never requested: for an operation that takes a cancellation where there is nothing to cancel it with.

### NullCancellation::subscribe()

```php
public function subscribe(Closure $callback): string
```

### NullCancellation::unsubscribe()

```php
public function unsubscribe(string $id): void
```

### NullCancellation::isRequested()

```php
public function isRequested(): bool
```

### NullCancellation::throwIfRequested()

```php
public function throwIfRequested(): void
```

## SignalCancellation

`final class Raphp\Async\SignalCancellation` implements `Raphp\Async\Cancellation`, `Amp\Cancellation`

Requested when the process receives one of the given signals, with a `SignalException` as the reason. Its
signal watchers do not keep the event loop running. Needs signal support in the loop (pcntl, ev or uv): not on
Windows.

### SignalCancellation::__construct()

```php
public function __construct(array|int $signals, string $message = 'Operation cancelled by signal')
```

- `@param` int|list<int> $signals

### SignalCancellation::__destruct()

```php
public function __destruct()
```

### SignalCancellation::subscribe()

```php
public function subscribe(Closure $callback): string
```

### SignalCancellation::unsubscribe()

```php
public function unsubscribe(string $id): void
```

### SignalCancellation::isRequested()

```php
public function isRequested(): bool
```

### SignalCancellation::throwIfRequested()

```php
public function throwIfRequested(): void
```

## SignalException

`class Raphp\Async\SignalException` extends `Amp\SignalException`

The reason a `SignalCancellation` gives: the previous exception of the `CancelledException` it throws.

**Bridge (until P10.12):** extends Amp's.

### SignalException::__construct()

```php
public function __construct(string $message = 'Operation cancelled by signal')
```

## TimeoutCancellation

`final class Raphp\Async\TimeoutCancellation` implements `Raphp\Async\Cancellation`, `Amp\Cancellation`

Requested by itself after a number of seconds, with a `TimeoutException` as the reason. Its timer does not
keep the event loop running, and is cancelled when the object is destroyed.

### TimeoutCancellation::__construct()

```php
public function __construct(float $timeout, string $message = 'Operation timed out')
```

### TimeoutCancellation::__destruct()

```php
public function __destruct()
```

### TimeoutCancellation::subscribe()

```php
public function subscribe(Closure $callback): string
```

### TimeoutCancellation::unsubscribe()

```php
public function unsubscribe(string $id): void
```

### TimeoutCancellation::isRequested()

```php
public function isRequested(): bool
```

### TimeoutCancellation::throwIfRequested()

```php
public function throwIfRequested(): void
```

## TimeoutException

`class Raphp\Async\TimeoutException` extends `Amp\TimeoutException`

The reason a `TimeoutCancellation` gives: the previous exception of the `CancelledException` it throws.

**Bridge (until P10.12):** extends Amp's.

### TimeoutException::__construct()

```php
public function __construct(string $message = 'Operation timed out')
```

## UnhandledFutureError

`final class Raphp\Async\UnhandledFutureError` extends `Error`

A future failed and nothing ever looked at it: thrown into the event loop (its error handler sees it) when the
future is destroyed. Await the future, subscribe to it (map, catch, finally), or call `Future::ignore()`.

### UnhandledFutureError::__construct()

```php
public function __construct(Throwable $previous, ?string $origin = NULL)
```
