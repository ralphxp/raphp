<?php

declare(strict_types=1);

namespace Raphp\Async\Internal;

use Closure;
use Raphp\Async\Cancellation;

/**
 * An Amp cancellation seen as Raphp's: its exceptions become Raphp's {@see \Raphp\Async\CancelledException}, with the
 * same reason. Made by {@see AmpBridge::cancellation()} only.
 *
 * @internal
 */
final class AmpCancellation implements Cancellation
{
    public function __construct(private readonly \Amp\Cancellation $inner) {}

    #[\Override]
    public function subscribe(Closure $callback): string
    {
        return $this->inner->subscribe(static function (\Amp\CancelledException $exception) use ($callback): void {
            $callback(AmpBridge::exception($exception));
        });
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
        try {
            $this->inner->throwIfRequested();
        } catch (\Amp\CancelledException $exception) {
            throw AmpBridge::exception($exception);
        }
    }
}
