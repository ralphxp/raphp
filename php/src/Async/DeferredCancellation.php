<?php

declare(strict_types=1);

namespace Raphp\Async;

use Raphp\Async\Internal\Cancellable;
use Throwable;

/**
 * A cancellation you request yourself: hand out {@see self::getCancellation()}, call {@see self::cancel()} when the
 * waiting should stop. Destroying it requests cancellation too, so nothing waits forever on a source that is gone.
 */
final class DeferredCancellation
{
    private readonly Cancellable $source;

    private readonly Cancellation $cancellation;

    public function __construct()
    {
        $this->source = new Cancellable();
        // A view without cancel(), so whoever receives the cancellation cannot request it.
        $this->cancellation = new Internal\ReadOnlyCancellation($this->source);
    }

    public function __destruct()
    {
        $this->source->cancel();
    }

    public function getCancellation(): Cancellation
    {
        return $this->cancellation;
    }

    public function isCancelled(): bool
    {
        return $this->source->isRequested();
    }

    /** @param ?Throwable $reason becomes the previous exception of the {@see CancelledException} */
    public function cancel(?Throwable $reason = null): void
    {
        $this->source->cancel($reason);
    }
}
