<?php

declare(strict_types=1);

namespace Raphp\Async;

use Closure;
use Raphp\Async\Internal\FutureState;
use Revolt\EventLoop;
use Throwable;
use ValueError;

/**
 * Runs `$work(...$arguments)` in a fiber of its own, starting on the next loop tick, and returns its future at once.
 *
 * @template T
 *
 * @param Closure(): T $work given `$arguments` when it runs (a closure that captures what it needs types better)
 *
 * @return Future<T>
 */
function async(Closure $work, mixed ...$arguments): Future
{
    /** @var ?Closure(FutureState<mixed>, Closure, array<mixed>): void $run */
    static $run = null;
    $run ??= static function (FutureState $state, Closure $work, array $arguments): void {
        $s = $state;
        $w = $work;
        // Let go of the arguments, so an exception's trace does not hold the state, and the arguments can be freed
        // while the work runs.
        $state = $work = null;
        try {
            $s->complete($w(...$arguments, ...($arguments = [])));
        } catch (Throwable $exception) {
            $s->error($exception);
        }
    };
    $state = new FutureState();
    EventLoop::queue($run, $state, $work, $arguments);

    return new Future($state);
}

/**
 * Suspends the current fiber for `$seconds`, letting the loop run other work.
 *
 * @param bool $reference false: the wait alone does not keep the event loop running
 *
 * @throws CancelledException if `$cancellation` is requested first
 */
function delay(float $seconds, bool $reference = true, ?Cancellation $cancellation = null): void
{
    $suspension = EventLoop::getSuspension();
    $timer = EventLoop::delay($seconds, static fn() => $suspension->resume());
    if (!$reference) {
        EventLoop::unreference($timer);
    }
    $cancellationId = $cancellation?->subscribe(static fn(CancelledException $exception) => $suspension->throw($exception));
    try {
        $suspension->suspend();
    } finally {
        EventLoop::cancel($timer);
        if ($cancellationId !== null) {
            $cancellation->unsubscribe($cancellationId);
        }
    }
}

/**
 * Every future's value, under its key. The first failure, in the order they complete, is thrown.
 *
 * @template K of array-key
 * @template V
 *
 * @param iterable<K, Future<V>> $futures
 *
 * @return array<K, V>
 */
function await(iterable $futures, ?Cancellation $cancellation = null): array
{
    $values = [];
    foreach (Future::iterate($futures, $cancellation) as $key => $future) {
        $values[$key] = $future->await();
    }

    return $values;
}

/**
 * Waits for every future, failed or not: `[$errors, $values]`, each under the future's key.
 *
 * @template K of array-key
 * @template V
 *
 * @param iterable<K, Future<V>> $futures
 *
 * @return array{array<K, Throwable>, array<K, V>}
 */
function awaitAll(iterable $futures, ?Cancellation $cancellation = null): array
{
    $values = [];
    $errors = [];
    foreach (Future::iterate($futures, $cancellation) as $key => $future) {
        try {
            $values[$key] = $future->await();
        } catch (Throwable $error) {
            $errors[$key] = $error;
        }
    }

    return [$errors, $values];
}

/**
 * The first future to complete: its value, or its failure thrown.
 *
 * @template V
 *
 * @param iterable<array-key, Future<V>> $futures
 *
 * @return V
 *
 * @throws CompositeLengthException when there is no future
 */
function awaitFirst(iterable $futures, ?Cancellation $cancellation = null): mixed
{
    foreach (Future::iterate($futures, $cancellation) as $first) {
        return $first->await();
    }

    throw new CompositeLengthException('awaitFirst() needs at least one future');
}

/**
 * The first future to succeed. Throws a {@see CompositeException} if all fail.
 *
 * @template V
 *
 * @param iterable<array-key, Future<V>> $futures
 *
 * @return V
 */
function awaitAny(iterable $futures, ?Cancellation $cancellation = null): mixed
{
    $values = awaitAnyN(1, $futures, $cancellation);

    return $values[array_key_first($values)];
}

/**
 * The first `$count` futures to succeed, under their keys. Throws a {@see CompositeException} once too many have
 * failed for `$count` to be reached.
 *
 * @template K of array-key
 * @template V
 *
 * @param positive-int $count
 * @param iterable<K, Future<V>> $futures
 *
 * @return non-empty-array<K, V>
 *
 * @throws CompositeLengthException when fewer than `$count` futures are given
 */
function awaitAnyN(int $count, iterable $futures, ?Cancellation $cancellation = null): array
{
    if ($count <= 0) { // @phpstan-ignore smallerOrEqual.alwaysFalse (callers outside PHPStan's view)
        throw new ValueError("awaitAnyN() needs a count above 0, got {$count}");
    }
    $values = [];
    $errors = [];
    foreach (Future::iterate($futures, $cancellation) as $key => $future) {
        try {
            $values[$key] = $future->await();
            if (count($values) === $count) {
                return $values;
            }
        } catch (Throwable $error) {
            $errors[$key] = $error;
        }
    }
    if (count($values) + count($errors) < $count) {
        throw new CompositeLengthException("awaitAnyN() needs at least {$count} futures");
    }

    throw new CompositeException($errors);
}
