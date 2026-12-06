<?php

declare(strict_types=1);

namespace Raphp\Http;

use Closure;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Raphp\Core\Clock\SystemClock;
use Raphp\Crypto\Crypto;
use Raphp\Http\Server\HttpErrorException;
use Raphp\Http\Server\Middleware;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;
use Raphp\Socket\InternetAddress;

/**
 * A limit on requests per client (plan P11.6): past it, the answer is 429 with `Retry-After`, and the handler does
 * not run.
 *
 * ```php
 * $routes->middleware(new RateLimit(limit: 60, seconds: 60));                       // 60 a minute per IP address
 * $api->middleware(new RateLimit(100, 10, RateLimitStrategy::TokenBucket,           // bursts of 100, then 10 a second
 *     key: static fn(Request $request): ?string => $request->getHeader('authorization')));
 * ```
 *
 * The key says whose requests count together: the client's IP address by default (behind a proxy, read the
 * address it passes on); return null to let a request through uncounted. Keys are kept hashed.
 *
 * The counts live in this process's memory: each HTTP process counts on its own, and a restart forgets them. At most
 * `$maxKeys` are kept; past that the least recently seen key is dropped (and starts afresh), so a flood of new
 * addresses cannot fill the memory.
 */
final class RateLimit implements Middleware
{
    /** @var array<string, array{float, float}> key => [count or tokens, window start or last refill], least recently seen first */
    private array $entries = [];

    /** @var Closure(Request): ?string */
    private readonly Closure $key;

    private readonly ClockInterface $clock;

    /**
     * @param int $limit requests allowed in `$seconds` (the bucket's size, for a token bucket)
     * @param int|float $seconds the window (the time to fill the bucket again)
     * @param (Closure(Request): ?string)|null $key whose requests count together; null for the client's IP address
     * @param int $maxKeys the most keys counted at once
     *
     * @throws InvalidArgumentException when the limit, the time or the size is not above 0
     */
    public function __construct(
        private readonly int $limit,
        private readonly int|float $seconds,
        private readonly RateLimitStrategy $strategy = RateLimitStrategy::FixedWindow,
        ?Closure $key = null,
        private readonly int $maxKeys = 100_000,
        ?ClockInterface $clock = null,
    ) {
        if ($limit < 1 || $seconds <= 0 || $maxKeys < 1) {
            throw new InvalidArgumentException('a rate limit\'s limit, seconds and number of keys are above 0');
        }
        $this->key = $key ?? static function (Request $request): string {
            $address = $request->getClient()->getRemoteAddress();

            return $address instanceof InternetAddress ? $address->getAddress() : $address->toString();
        };
        $this->clock = $clock ?? new SystemClock();
    }

    public function handleRequest(Request $request, RequestHandler $requestHandler): Response
    {
        $key = ($this->key)($request);
        if ($key !== null) {
            $wait = $this->take(Crypto::hash($key, 16), (float) $this->clock->now()->format('U.u'));
            if ($wait > 0) {
                throw new HttpErrorException(HttpStatus::TOO_MANY_REQUESTS, 'Too many requests: try again in ' . $wait . ($wait === 1 ? ' second' : ' seconds'), null, ['retry-after' => (string) $wait]);
            }
        }

        return $requestHandler->handleRequest($request);
    }

    /** How many keys are counted now: for metrics. Keys whose window has ended are let go as requests come. */
    public function keys(): int
    {
        return \count($this->entries);
    }

    /** Counts a request; the whole seconds to wait when it is over the limit, else 0. */
    private function take(string $key, float $now): int
    {
        $this->forgetIdle($now);
        $entry = $this->entries[$key] ?? null;
        unset($this->entries[$key]); // set again below: the most recently seen go last
        $oldest = array_key_first($this->entries);
        if ($entry === null && $oldest !== null && \count($this->entries) >= $this->maxKeys) {
            unset($this->entries[$oldest]);
        }

        if ($this->strategy === RateLimitStrategy::FixedWindow) {
            [$count, $start] = $entry !== null && $now < $entry[1] + $this->seconds ? $entry : [0.0, $now];
            if ($count >= $this->limit) {
                $this->entries[$key] = [$count, $start];

                return self::seconds($start + $this->seconds - $now);
            }
            $this->entries[$key] = [$count + 1, $start];

            return 0;
        }

        $rate = $this->limit / $this->seconds; // tokens a second
        [$tokens, $last] = $entry ?? [(float) $this->limit, $now];
        $tokens = min((float) $this->limit, $tokens + ($now - $last) * $rate);
        if ($tokens < 1) {
            $this->entries[$key] = [$tokens, $now];

            return self::seconds((1 - $tokens) / $rate);
        }
        $this->entries[$key] = [$tokens - 1, $now];

        return 0;
    }

    /** A wait in whole seconds, at least 1, rounded up (but not for a float's last digit: 10.000000000000002 is 10). */
    private static function seconds(float $wait): int
    {
        return max(1, (int) ceil(round($wait, 6)));
    }

    /**
     * Drops, least recently seen first, the keys that would start afresh anyway: a window that has ended, a bucket
     * full again.
     */
    private function forgetIdle(float $now): void
    {
        foreach ($this->entries as $key => [, $since]) {
            if ($now < $since + $this->seconds) {
                break;
            }
            unset($this->entries[$key]);
        }
    }
}
