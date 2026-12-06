<?php

declare(strict_types=1);

namespace Raphp\Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;

/**
 * The real time, shifted: it runs at the real pace (so the event loop's timers agree with it), from wherever a test
 * puts it, a moment before a minute boundary say.
 */
final class ShiftedClock implements ClockInterface
{
    private float $offset = 0.0;

    public function now(): DateTimeImmutable
    {
        $time = microtime(true) + $this->offset;

        return (new DateTimeImmutable('@' . \sprintf('%.6F', $time)))->setTimezone(new DateTimeZone('UTC'));
    }

    /** Sets the clock so that it reads `$seconds` before the next whole minute; returns that minute, as a Unix time. */
    public function beforeMinute(float $seconds): int
    {
        $now = microtime(true) + $this->offset;
        $boundary = (intdiv((int) floor($now), 60) + 1) * 60;
        $this->offset += $boundary - $seconds - $now;

        return $boundary;
    }

    public function seconds(): float
    {
        return microtime(true) + $this->offset;
    }
}
