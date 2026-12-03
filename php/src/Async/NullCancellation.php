<?php

declare(strict_types=1);

namespace Raphp\Async;

use Closure;

/** Never requested: for an operation that takes a cancellation where there is nothing to cancel it with. */
final class NullCancellation implements Cancellation
{
    #[\Override]
    public function subscribe(Closure $callback): string
    {
        return 'null';
    }

    #[\Override]
    public function unsubscribe(string $id): void {}

    #[\Override]
    public function isRequested(): bool
    {
        return false;
    }

    #[\Override]
    public function throwIfRequested(): void {}
}
