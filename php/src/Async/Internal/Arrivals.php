<?php

declare(strict_types=1);

namespace Raphp\Async\Internal;

use Raphp\Async\CancelledException;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;
use SplQueue;

/**
 * The futures of {@see \Raphp\Async\Future::iterate()} as they complete: a queue the completion callbacks fill, and a
 * fiber that waits on it. A cancellation ends the wait, not the futures.
 *
 * @internal
 *
 * @template K of array-key
 * @template F
 */
final class Arrivals
{
    /** @var SplQueue<array{K, F}> */
    private readonly SplQueue $queue;

    /** @var ?Suspension<null> */
    private ?Suspension $waiting = null;

    private ?CancelledException $cancelled = null;

    public function __construct()
    {
        $this->queue = new SplQueue();
    }

    /**
     * @param K $key
     * @param F $future
     */
    public function arrive(int|string $key, mixed $future): void
    {
        $this->queue->enqueue([$key, $future]);
        $this->wake()?->resume();
    }

    public function cancel(CancelledException $exception): void
    {
        $this->cancelled = $exception;
        $this->wake()?->throw($exception);
    }

    /**
     * The next arrival, waiting for it if there is none yet.
     *
     * @return array{K, F}
     *
     * @throws CancelledException
     */
    public function next(): array
    {
        if ($this->queue->isEmpty()) {
            if ($this->cancelled !== null) {
                throw $this->cancelled;
            }
            $this->waiting = EventLoop::getSuspension();
            $this->waiting->suspend();
        }

        return $this->queue->dequeue();
    }

    /** @return ?Suspension<null> */
    private function wake(): ?Suspension
    {
        $waiting = $this->waiting;
        $this->waiting = null;

        return $waiting;
    }
}
