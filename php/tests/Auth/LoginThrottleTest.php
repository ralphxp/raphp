<?php

declare(strict_types=1);

namespace Raphp\Tests\Auth;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Raphp\Auth\LoginThrottle;
use Raphp\Tests\Support\MovableClock;

/** Counting failed logins (plan P9.6): per account, per address, the window, a success, and the memory bound. */
final class LoginThrottleTest extends TestCase
{
    private MovableClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MovableClock(new DateTimeImmutable('2026-12-02 12:00:00'));
    }

    public function testAnAccountWaitsForTheRestOfItsWindow(): void
    {
        $throttle = new LoginThrottle(perAccount: 3, perAddress: 100, window: 600, clock: $this->clock);
        $throttle->failed('ada', '10.0.0.1');
        $this->clock->advance(100);
        $throttle->failed('ada', '10.0.0.2');
        self::assertSame(0, $throttle->retryAfter('ada', '10.0.0.3'), 'two failures of three');
        $throttle->failed(' ADA ', '10.0.0.3');

        self::assertSame(500, $throttle->retryAfter('ada', '10.0.0.9'), 'from the first failure, from any address');
        self::assertSame(0, $throttle->retryAfter('grace', '10.0.0.1'), 'other accounts go on');
        $this->clock->advance(499);
        self::assertSame(1, $throttle->retryAfter('Ada', '10.0.0.9'));
        $this->clock->advance(1);
        self::assertSame(0, $throttle->retryAfter('ada', '10.0.0.9'));

        $throttle->failed('ada', '10.0.0.1');
        self::assertSame(0, $throttle->retryAfter('ada', '10.0.0.1'), 'a new window, counting from one');
    }

    public function testAFailureAsTheWindowEndsStartsANewOne(): void
    {
        $throttle = new LoginThrottle(perAccount: 1, perAddress: 100, window: 60, clock: $this->clock);
        $throttle->failed('ada', '10.0.0.1');
        $this->clock->advance(60);
        self::assertSame(0, $throttle->retryAfter('ada', '10.0.0.1'), 'the window has ended');

        $throttle->failed('ada', '10.0.0.1');

        self::assertSame(60, $throttle->retryAfter('ada', '10.0.0.1'), 'a whole new window, not the end of the old one');
    }

    public function testAnAddressWaitsWhateverTheAccount(): void
    {
        $throttle = new LoginThrottle(perAccount: 100, perAddress: 2, window: 60, clock: $this->clock);
        $throttle->failed('a', '10.0.0.1');
        $throttle->failed('b', '10.0.0.1');

        self::assertSame(60, $throttle->retryAfter('c', '10.0.0.1'));
        self::assertSame(0, $throttle->retryAfter('c', '10.0.0.2'));
        $throttle->succeeded('c');
        self::assertSame(60, $throttle->retryAfter('a', '10.0.0.1'), 'a success does not clear the address');
    }

    public function testASuccessClearsTheAccount(): void
    {
        $throttle = new LoginThrottle(perAccount: 2, clock: $this->clock);
        $throttle->failed('ada', '10.0.0.1');
        $throttle->succeeded('Ada ');
        $throttle->failed('ada', '10.0.0.1');

        self::assertSame(0, $throttle->retryAfter('ada', '10.0.0.2'));
        $throttle->failed('ada', '10.0.0.1');
        self::assertSame(900, $throttle->retryAfter('ada', '10.0.0.2'), 'the default window is 15 minutes');
    }

    public function testTheCountsAreBounded(): void
    {
        $throttle = new LoginThrottle(perAccount: 1, perAddress: 1000, window: 60, maxEntries: 3, clock: $this->clock);
        foreach (['a', 'b', 'c'] as $account) {
            $throttle->failed($account, '10.0.0.1');
        }
        self::assertSame(60, $throttle->retryAfter('a', '10.0.0.2'));

        $throttle->failed('d', '10.0.0.1');
        self::assertSame(0, $throttle->retryAfter('a', '10.0.0.2'), 'the oldest was dropped');
        self::assertSame(60, $throttle->retryAfter('b', '10.0.0.2'));
        self::assertSame(60, $throttle->retryAfter('d', '10.0.0.2'));

        $this->clock->advance(60);
        $throttle->failed('e', '10.0.0.1');
        self::assertSame(60, $throttle->retryAfter('e', '10.0.0.2'));
        foreach (['b', 'c', 'd'] as $account) {
            self::assertSame(0, $throttle->retryAfter($account, '10.0.0.2'), "{$account}: its window has ended");
        }
        $throttle->failed('f', '10.0.0.1');
        $throttle->failed('g', '10.0.0.1');
        self::assertSame(60, $throttle->retryAfter('e', '10.0.0.2'), 'ended windows were swept first, so e stays');
    }

    public function testLimitsAreChecked(): void
    {
        foreach ([[0, 1, 1, 1], [1, 0, 1, 1], [1, 1, 0, 1], [1, 1, 1, 0]] as [$account, $address, $window, $entries]) {
            try {
                new LoginThrottle($account, $address, $window, $entries);
                self::fail('accepted a zero');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('1 or more', $exception->getMessage());
            }
        }
    }
}
