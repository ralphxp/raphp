<?php

declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;

/**
 * The fixture's wall clock (P11.9): the real time, shifted so that a minute boundary comes `$before` seconds after the
 * application is made. It runs at the real pace, so the scheduler's timers agree with it.
 */
final class NearMinuteClock implements ClockInterface
{
    public readonly int $boundary;

    private readonly float $offset;

    public function __construct(float $before)
    {
        $now = microtime(true);
        $this->boundary = (intdiv((int) floor($now), 60) + 2) * 60;
        $this->offset = $this->boundary - $before - $now;
    }

    public function now(): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . \sprintf('%.6F', microtime(true) + $this->offset)))->setTimezone(new DateTimeZone('UTC'));
    }
}
