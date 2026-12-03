<?php

declare(strict_types=1);

namespace Raphp\Async;

use Raphp\Async\Internal\FutureState;
use Throwable;

/**
 * The completing side of a {@see Future}: hand out {@see self::getFuture()}, then call complete() or error() once.
 *
 * @template T
 */
final class DeferredFuture
{
    /** @var FutureState<T> */
    private readonly FutureState $state;

    /** @var Future<T> */
    private readonly Future $future;

    public function __construct()
    {
        $this->state = new FutureState();
        $this->future = new Future($this->state);
    }

    /**
     * @param T $value
     *
     * @throws \Error if it is already complete
     */
    public function complete(mixed $value = null): void
    {
        $this->state->complete($value);
    }

    /** @throws \Error if it is already complete */
    public function error(Throwable $error): void
    {
        $this->state->error($error);
    }

    public function isComplete(): bool
    {
        return $this->state->isComplete();
    }

    /** @return Future<T> */
    public function getFuture(): Future
    {
        return $this->future;
    }
}
