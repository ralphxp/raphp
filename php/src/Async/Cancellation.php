<?php

declare(strict_types=1);

namespace Raphp\Async;

use Closure;

/**
 * A request to stop waiting, given to any operation that may wait (plan P10.2).
 *
 * Callbacks run from the event loop, never inside {@see self::subscribe()}; a callback for a cancellation already
 * requested is queued at once. The ids subscribe() returns are only meaningful to the same cancellation.
 *
 * **Bridge (until P10.12):** this interface extends Amp's, so a Raphp cancellation can be handed to the Amp packages
 * not yet replaced. Removing `extends` is all the bridge's end needs here.
 */
interface Cancellation extends \Amp\Cancellation
{
    /**
     * @param Closure(CancelledException): void $callback run once, from the event loop, when cancellation is requested
     *
     * @return string an id for {@see self::unsubscribe()}
     */
    public function subscribe(Closure $callback): string;

    /** Forgets a callback. A callback already queued may still run. */
    public function unsubscribe(string $id): void;

    public function isRequested(): bool;

    /** @throws CancelledException if cancellation has been requested */
    public function throwIfRequested(): void;
}
