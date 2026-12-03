<?php

declare(strict_types=1);

namespace Raphp\Async;

use Closure;
use Raphp\Async\Internal\Cancellable;
use Revolt\EventLoop;

/**
 * Requested by itself after a number of seconds, with a {@see TimeoutException} as the reason. Its timer does not
 * keep the event loop running, and is cancelled when the object is destroyed.
 */
final class TimeoutCancellation implements Cancellation
{
    private readonly Cancellable $source;

    private readonly string $timer;

    public function __construct(float $timeout, string $message = 'Operation timed out')
    {
        $this->source = $source = new Cancellable();
        $this->timer = EventLoop::unreference(EventLoop::delay($timeout, static function () use ($source, $message): void {
            $source->cancel(new TimeoutException($message));
        }));
    }

    public function __destruct()
    {
        EventLoop::cancel($this->timer);
    }

    #[\Override]
    public function subscribe(Closure $callback): string
    {
        return $this->source->subscribe($callback);
    }

    #[\Override]
    public function unsubscribe(string $id): void
    {
        $this->source->unsubscribe($id);
    }

    #[\Override]
    public function isRequested(): bool
    {
        return $this->source->isRequested();
    }

    #[\Override]
    public function throwIfRequested(): void
    {
        $this->source->throwIfRequested();
    }
}
