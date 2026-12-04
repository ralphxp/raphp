<?php

declare(strict_types=1);

namespace Raphp\Http\Internal;

use Closure;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;

/**
 * One lock per key, in this process, taken in turn (first come, first served): what keeps two requests of one
 * browser from changing its session at once.
 *
 * @internal
 */
final class KeyedLocks
{
    /** @var array<string, list<Suspension<null>>> a held key, and the fibers waiting for it */
    private array $held = [];

    /**
     * Waits for the key, takes it, and returns its release (calling that more than once does nothing more).
     *
     * @return Closure(): void
     */
    public function acquire(string $key): Closure
    {
        if (array_key_exists($key, $this->held)) {
            /** @var Suspension<null> $suspension */
            $suspension = EventLoop::getSuspension();
            $this->held[$key][] = $suspension;
            $suspension->suspend(); // the lock is handed over by the release before
        } else {
            $this->held[$key] = [];
        }
        $released = false;

        return function () use ($key, &$released): void {
            if ($released) {
                return;
            }
            $released = true;
            $next = array_shift($this->held[$key]);
            if ($next === null) {
                unset($this->held[$key]);

                return;
            }
            $next->resume(null);
        };
    }

    public function isHeld(string $key): bool
    {
        return array_key_exists($key, $this->held);
    }
}
