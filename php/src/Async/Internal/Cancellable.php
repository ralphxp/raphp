<?php

declare(strict_types=1);

namespace Raphp\Async\Internal;

use Closure;
use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Revolt\EventLoop;
use Throwable;

/**
 * The cancellation behind {@see \Raphp\Async\DeferredCancellation}, {@see \Raphp\Async\TimeoutCancellation} and
 * {@see \Raphp\Async\SignalCancellation}: requested once, by cancel(), and every callback queued on the loop with one
 * shared exception.
 *
 * @internal
 */
final class Cancellable implements Cancellation
{
    /** @var non-empty-string */
    private string $nextId = 'a';

    /** @var array<string, Closure(CancelledException): void> */
    private array $callbacks = [];

    private bool $requested = false;

    private ?Throwable $reason = null;

    private ?CancelledException $exception = null;

    public function cancel(?Throwable $reason = null): void
    {
        if ($this->requested) {
            return;
        }
        $this->requested = true;
        $this->reason = $reason;
        $callbacks = $this->callbacks;
        $this->callbacks = [];
        if ($callbacks !== []) {
            $exception = $this->exception();
            foreach ($callbacks as $callback) {
                EventLoop::queue($callback, $exception);
            }
        }
    }

    /** Requests cancellation with this very exception (a {@see \Raphp\Async\CompositeCancellation} passes one on). */
    public function cancelWith(CancelledException $exception): void
    {
        if ($this->requested) {
            return;
        }
        $this->exception = $exception;
        $this->cancel($exception->getPrevious());
    }

    #[\Override]
    public function subscribe(Closure $callback): string
    {
        $id = $this->nextId;
        $this->nextId = str_increment($id);
        if ($this->requested) {
            EventLoop::queue($callback, $this->exception());
        } else {
            $this->callbacks[$id] = $callback;
        }

        return $id;
    }

    #[\Override]
    public function unsubscribe(string $id): void
    {
        unset($this->callbacks[$id]);
    }

    #[\Override]
    public function isRequested(): bool
    {
        return $this->requested;
    }

    #[\Override]
    public function throwIfRequested(): void
    {
        if ($this->requested) {
            throw $this->exception();
        }
    }

    private function exception(): CancelledException
    {
        return $this->exception ??= new CancelledException($this->reason);
    }
}
