<?php

declare(strict_types=1);

namespace Raphp\Async\Internal;

use Closure;
use Raphp\Async\Cancellation;

/**
 * Another cancellation seen without the means to request it: what {@see \Raphp\Async\DeferredCancellation},
 * {@see \Raphp\Async\TimeoutCancellation} and {@see \Raphp\Async\SignalCancellation} hand out or wrap.
 *
 * @internal
 */
final class ReadOnlyCancellation implements Cancellation
{
    public function __construct(private readonly Cancellation $inner) {}

    #[\Override]
    public function subscribe(Closure $callback): string
    {
        return $this->inner->subscribe($callback);
    }

    #[\Override]
    public function unsubscribe(string $id): void
    {
        $this->inner->unsubscribe($id);
    }

    #[\Override]
    public function isRequested(): bool
    {
        return $this->inner->isRequested();
    }

    #[\Override]
    public function throwIfRequested(): void
    {
        $this->inner->throwIfRequested();
    }
}
