<?php

declare(strict_types=1);

namespace Raphp\Async;

use Closure;
use Raphp\Async\Internal\Cancellable;

/**
 * Requested as soon as any of the given cancellations is, with that one's exception. It stops listening to the others
 * then, and when it is destroyed.
 */
final class CompositeCancellation implements Cancellation
{
    /** @var list<array{Cancellation, string}> */
    private array $sources = [];

    private readonly Cancellable $target;

    /** An Amp cancellation goes through `Internal\AmpBridge::cancellation()` first, while the bridge lasts. */
    public function __construct(Cancellation ...$cancellations)
    {
        // The sources hold a callback on the target only, not on this object, so they do not keep it alive.
        $this->target = $target = new Cancellable();
        $onCancel = static function (CancelledException $exception) use ($target): void {
            $target->cancelWith($exception);
        };
        foreach ($cancellations as $cancellation) {
            $this->sources[] = [$cancellation, $cancellation->subscribe($onCancel)];
        }
        // Once one has fired, the others need not be listened to.
        $sources = &$this->sources;
        $target->subscribe(static function () use (&$sources): void {
            foreach ($sources as [$source, $id]) {
                $source->unsubscribe($id);
            }
            $sources = [];
        });
    }

    public function __destruct()
    {
        foreach ($this->sources as [$source, $id]) {
            $source->unsubscribe($id);
        }
        $this->sources = [];
    }

    #[\Override]
    public function subscribe(Closure $callback): string
    {
        return $this->target->subscribe($callback);
    }

    #[\Override]
    public function unsubscribe(string $id): void
    {
        $this->target->unsubscribe($id);
    }

    #[\Override]
    public function isRequested(): bool
    {
        if ($this->target->isRequested()) {
            return true;
        }
        // The sources are asked directly: their callbacks reach the target later, from the loop.
        foreach ($this->sources as [$source]) {
            if ($source->isRequested()) {
                return true;
            }
        }

        return false;
    }

    #[\Override]
    public function throwIfRequested(): void
    {
        $this->target->throwIfRequested();
        foreach ($this->sources as [$source]) {
            $source->throwIfRequested();
        }
    }
}
