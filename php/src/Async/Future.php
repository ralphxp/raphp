<?php

declare(strict_types=1);

namespace Raphp\Async;

use Closure;
use Generator;
use Raphp\Async\Internal\Arrivals;
use Raphp\Async\Internal\FutureState;
use Revolt\EventLoop;
use Throwable;
use TypeError;

/**
 * A value that will be there later: the result of {@see async()}, or of a {@see DeferredFuture}.
 *
 * {@see self::await()} suspends the current fiber until the value is there and returns it, or throws the error the
 * work ended with. A failed future that nobody awaits or subscribes to is reported to the event loop when it is
 * destroyed ({@see UnhandledFutureError}); {@see self::ignore()} says that is intended.
 *
 * @template-covariant T
 */
final class Future
{
    /** @param FutureState<T> $state */
    public function __construct(private readonly FutureState $state) {}

    /**
     * @template V
     *
     * @param V $value
     *
     * @return self<V>
     */
    public static function complete(mixed $value = null): self
    {
        /** @var FutureState<V> $state */
        $state = new FutureState();
        $state->complete($value);

        return new self($state);
    }

    /** @return self<never> */
    public static function error(Throwable $error): self
    {
        /** @var FutureState<never> $state */
        $state = new FutureState();
        $state->error($error);

        return new self($state);
    }

    /**
     * Gives the futures back in the order they complete, each under its key. Waiting between two is cancelled by
     * `$cancellation`; the futures themselves are not. An iterable that is not an array is read whole first.
     *
     * @template K of array-key
     * @template V
     *
     * @param iterable<K, self<V>> $futures
     *
     * @return Generator<K, self<V>, null, void>
     */
    public static function iterate(iterable $futures, ?Cancellation $cancellation = null): Generator
    {
        $futures = is_array($futures) ? $futures : iterator_to_array($futures);
        $states = [];
        foreach ($futures as $key => $future) { // all checked before any subscription, so a refusal leaves nothing behind
            $states[$key] = self::stateOf($future);
        }
        /** @var Arrivals<K, self<V>> $arrivals */
        $arrivals = new Arrivals();
        $subscriptions = [];
        foreach ($states as $key => $state) {
            $future = $futures[$key];
            $subscriptions[] = [$state, $state->subscribe(static fn() => $arrivals->arrive($key, $future))];
        }
        $cancellationId = $cancellation?->subscribe($arrivals->cancel(...));

        try {
            for ($left = count($futures); $left > 0; --$left) {
                [$key, $future] = $arrivals->next();

                yield $key => $future;
            }
        } finally {
            foreach ($subscriptions as [$state, $id]) {
                $state->unsubscribe($id);
            }
            if ($cancellation !== null && $cancellationId !== null) {
                $cancellation->unsubscribe($cancellationId);
            }
        }
    }

    /** @return FutureState<mixed> */
    private static function stateOf(mixed $future): FutureState
    {
        if (!$future instanceof self) {
            throw new TypeError('Future::iterate() takes futures only, got ' . get_debug_type($future));
        }

        return $future->state;
    }

    public function isComplete(): bool
    {
        return $this->state->isComplete();
    }

    /**
     * Says that a failure of this future may go unseen: it is not reported to the event loop.
     *
     * @return self<T>
     */
    public function ignore(): self
    {
        $this->state->ignore();

        return $this;
    }

    /**
     * A future of `$map($value)` once this one succeeds; a failure passes through unchanged.
     *
     * @template R
     *
     * @param Closure(T): R $map
     *
     * @return self<R>
     */
    public function map(Closure $map): self
    {
        /** @var FutureState<R> $state */
        $state = new FutureState();
        $this->state->subscribe(static function (?Throwable $error, mixed $value) use ($state, $map): void {
            if ($error !== null) {
                $state->error($error);

                return;
            }
            try {
                $state->complete($map($value));
            } catch (Throwable $exception) {
                $state->error($exception);
            }
        });

        return new self($state);
    }

    /**
     * A future of this one's value, or of `$catch($error)` if this one fails.
     *
     * @template R
     *
     * @param Closure(Throwable): R $catch
     *
     * @return self<R|T>
     */
    public function catch(Closure $catch): self
    {
        /** @var FutureState<R|T> $state */
        $state = new FutureState();
        $this->state->subscribe(static function (?Throwable $error, mixed $value) use ($state, $catch): void {
            if ($error === null) {
                $state->complete($value);

                return;
            }
            try {
                $state->complete($catch($error));
            } catch (Throwable $exception) {
                $state->error($exception);
            }
        });

        return new self($state);
    }

    /**
     * A future that ends as this one does, after `$finally()` has run (an exception from it replaces the result).
     *
     * @param Closure(): void $finally
     *
     * @return self<T>
     */
    public function finally(Closure $finally): self
    {
        /** @var FutureState<T> $state */
        $state = new FutureState();
        $this->state->subscribe(static function (?Throwable $error, mixed $value) use ($state, $finally): void {
            try {
                $finally();
                if ($error !== null) {
                    $state->error($error);
                } else {
                    $state->complete($value);
                }
            } catch (Throwable $exception) {
                $state->error($exception);
            }
        });

        return new self($state);
    }

    /**
     * Suspends the current fiber until the value is there, and returns it. Always passes through the event loop once,
     * even when the future is already complete, so an await is a point where other work can run.
     *
     * @return T
     *
     * @throws CancelledException if `$cancellation` is requested first (the work itself goes on)
     * @throws Throwable the error the work ended with
     */
    public function await(?Cancellation $cancellation = null): mixed
    {
        $suspension = EventLoop::getSuspension();
        $callbackId = $this->state->subscribe(static function (?Throwable $error, mixed $value) use ($suspension): void {
            if ($error !== null) {
                $suspension->throw($error);
            } else {
                $suspension->resume($value);
            }
        });
        if ($cancellation === null) {
            return $suspension->suspend();
        }

        $state = $this->state;
        $cancellationId = $cancellation->subscribe(static function (CancelledException $exception) use ($callbackId, $suspension, $state): void {
            $state->unsubscribe($callbackId);
            if (!$state->isComplete()) { // when complete, the result is already on its way
                $suspension->throw($exception);
            }
        });

        try {
            return $suspension->suspend();
        } finally {
            $cancellation->unsubscribe($cancellationId);
        }
    }
}
