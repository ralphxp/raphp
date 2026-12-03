<?php

declare(strict_types=1);

namespace Raphp\Async;

use Closure;
use Raphp\Async\Internal\Cancellable;
use Revolt\EventLoop;

/**
 * Requested when the process receives one of the given signals, with a {@see SignalException} as the reason. Its
 * signal watchers do not keep the event loop running. Needs signal support in the loop (pcntl, ev or uv): not on
 * Windows.
 */
final class SignalCancellation implements Cancellation
{
    private readonly Cancellable $source;

    /** @var list<string> */
    private readonly array $watchers;

    /** @param int|list<int> $signals */
    public function __construct(int|array $signals, string $message = 'Operation cancelled by signal')
    {
        $this->source = $source = new Cancellable();
        $onSignal = static function () use ($source, $message): void {
            $source->cancel(new SignalException($message)); // the watchers go with this object (see __destruct)
        };
        $watchers = [];
        foreach (is_int($signals) ? [$signals] : $signals as $signal) {
            $watchers[] = EventLoop::unreference(EventLoop::onSignal($signal, $onSignal));
        }
        $this->watchers = $watchers;
    }

    public function __destruct()
    {
        foreach ($this->watchers as $watcher) {
            EventLoop::cancel($watcher);
        }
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
