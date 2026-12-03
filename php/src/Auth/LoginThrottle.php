<?php

declare(strict_types=1);

namespace Raphp\Auth;

use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Raphp\Core\Clock\SystemClock;
use Raphp\Crypto\Crypto;

/**
 * Slows down password guessing (plan P9.6): it counts failed logins per account and per client address, and refuses
 * further attempts for the rest of the window once either count is reached. The account count stops guessing at one
 * user's password from many addresses; the address count stops one address trying many accounts.
 *
 * The counts live in this process's memory, at most `$maxEntries` of each (the oldest windows are dropped first).
 * A success clears the account's count, not the address's.
 */
final class LoginThrottle
{
    /** @var array<string, array{int, int}> account key => [failures, window start], oldest window first */
    private array $accounts = [];

    /** @var array<string, array{int, int}> address key => [failures, window start], oldest window first */
    private array $addresses = [];

    private readonly ClockInterface $clock;

    /**
     * @param int $perAccount failures allowed for one account in a window
     * @param int $perAddress failures allowed from one address in a window
     * @param int $window the window's length in seconds, from the first failure
     * @param int $maxEntries the most accounts, and the most addresses, counted at once
     *
     * @throws InvalidArgumentException when a value is below 1
     */
    public function __construct(
        private readonly int $perAccount = 10,
        private readonly int $perAddress = 100,
        private readonly int $window = 900,
        private readonly int $maxEntries = 100_000,
        ?ClockInterface $clock = null,
    ) {
        if (min($perAccount, $perAddress, $window, $maxEntries) < 1) {
            throw new InvalidArgumentException('the throttle\'s limits, window and size are 1 or more');
        }
        $this->clock = $clock ?? new SystemClock();
    }

    /** Seconds until this login from this address may be tried again; 0 when it may be tried now. */
    public function retryAfter(string $login, string $address): int
    {
        $now = $this->clock->now()->getTimestamp();

        return max(
            self::wait($this->accounts, self::accountKey($login), $this->perAccount, $this->window, $now),
            self::wait($this->addresses, self::addressKey($address), $this->perAddress, $this->window, $now),
        );
    }

    /** Counts a failed login. */
    public function failed(string $login, string $address): void
    {
        $now = $this->clock->now()->getTimestamp();
        $this->count($this->accounts, self::accountKey($login), $now);
        $this->count($this->addresses, self::addressKey($address), $now);
    }

    /** Clears the account's count after a successful login. */
    public function succeeded(string $login): void
    {
        unset($this->accounts[self::accountKey($login)]);
    }

    /** @param array<string, array{int, int}> $entries */
    private static function wait(array $entries, string $key, int $limit, int $window, int $now): int
    {
        if (!isset($entries[$key])) {
            return 0;
        }
        [$failures, $start] = $entries[$key];
        $left = $start + $window - $now;

        return $failures >= $limit && $left > 0 ? $left : 0;
    }

    /** @param array<string, array{int, int}> $entries */
    private function count(array &$entries, string $key, int $now): void
    {
        foreach ($entries as $oldest => [, $start]) {
            if ($start + $this->window > $now) {
                break;
            }
            unset($entries[$oldest]); // windows that have ended, oldest first
        }
        if (isset($entries[$key])) {
            ++$entries[$key][0];

            return;
        }
        $oldest = array_key_first($entries);
        if ($oldest !== null && count($entries) >= $this->maxEntries) {
            unset($entries[$oldest]);
        }
        $entries[$key] = [1, $now];
    }

    /** Logins differ only in case and surrounding space for most stores; they count as one. */
    private static function accountKey(string $login): string
    {
        return Crypto::hash(strtolower(trim($login)), 16);
    }

    private static function addressKey(string $address): string
    {
        return Crypto::hash($address, 16);
    }
}
