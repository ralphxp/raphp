<?php

declare(strict_types=1);

namespace Raphp\Tests\Support;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;

/** A clock a test moves on by hand. */
final class MovableClock implements ClockInterface
{
    public function __construct(private DateTimeImmutable $now) {}

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(int|float $seconds): void
    {
        $this->now = $this->now->modify('+' . (int) round($seconds * 1_000_000) . ' microseconds');
    }
}
