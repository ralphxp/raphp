<?php

declare(strict_types=1);

namespace Raphp\Socket\Internal;

use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Revolt\EventLoop;

/**
 * Waits once for a resource to be readable or writable, on the event loop; a cancellation ends the wait.
 *
 * @internal
 */
final class Wait
{
    /** @param resource $resource */
    public static function readable($resource, ?Cancellation $cancellation = null): void
    {
        self::until(static fn(\Closure $wake): string => EventLoop::onReadable($resource, $wake), $cancellation);
    }

    /** @param resource $resource */
    public static function writable($resource, ?Cancellation $cancellation = null): void
    {
        self::until(static fn(\Closure $wake): string => EventLoop::onWritable($resource, $wake), $cancellation);
    }

    /** @param \Closure(\Closure(string): void): string $watch */
    private static function until(\Closure $watch, ?Cancellation $cancellation): void
    {
        $cancellation?->throwIfRequested();
        /** @var \Revolt\EventLoop\Suspension<null> $suspension */
        $suspension = EventLoop::getSuspension();
        $watcher = $watch(static function (string $watcher) use ($suspension): void {
            EventLoop::cancel($watcher);
            $suspension->resume(null);
        });
        $id = $cancellation?->subscribe(static function (CancelledException $exception) use ($watcher, $suspension): void {
            EventLoop::cancel($watcher);
            $suspension->throw($exception);
        });
        try {
            $suspension->suspend();
        } finally {
            EventLoop::cancel($watcher);
            if ($cancellation !== null && $id !== null) {
                $cancellation->unsubscribe($id);
            }
        }
    }
}
