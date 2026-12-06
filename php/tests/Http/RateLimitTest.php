<?php

declare(strict_types=1);

namespace Raphp\Tests\Http;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Raphp\Http\RateLimit;
use Raphp\Http\RateLimitStrategy;
use Raphp\Http\Server\ClosureRequestHandler;
use Raphp\Http\Server\HttpErrorException;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Http\Uri;
use Raphp\Tests\Support\MovableClock;
use Raphp\Tests\Support\TestClient;

/**
 * Rate limits (plan P11.6): a burst is cut at the limit with 429 and `Retry-After`, the handler not run; a fixed
 * window starts afresh when it ends, a token bucket fills again at its rate; per IP address or per key; the number of
 * keys kept is bounded.
 */
final class RateLimitTest extends TestCase
{
    private MovableClock $clock;

    private int $handled = 0;

    protected function setUp(): void
    {
        $this->clock = new MovableClock(new DateTimeImmutable('2026-12-06 10:00:00.000000'));
    }

    public function testAFixedWindowCutsABurstAtTheLimit(): void
    {
        $limit = new RateLimit(limit: 5, seconds: 60, clock: $this->clock);

        self::assertSame([200, 200, 200, 200, 200, 429, 429], $this->burst($limit, 7));
        self::assertSame(5, $this->handled, 'the handler does not run past the limit');
        $refused = $this->refusal($limit);
        self::assertSame(['retry-after' => '60'], $refused->getHeaders());
        self::assertSame('Too many requests: try again in 60 seconds', $refused->getReason());

        $this->clock->advance(59.5);
        self::assertSame(['retry-after' => '1'], $this->refusal($limit)->getHeaders(), 'half a second left: 1, never 0');
        self::assertSame('Too many requests: try again in 1 second', $this->refusal($limit)->getReason());
        $this->clock->advance(0.5);
        self::assertSame([200, 200, 200, 200, 200, 429], $this->burst($limit, 6), 'the window ended: a new one');
    }

    public function testAFixedWindowStartsWithTheFirstRequest(): void
    {
        $limit = new RateLimit(limit: 2, seconds: 10, clock: $this->clock);

        $this->burst($limit, 1);
        $this->clock->advance(8);
        self::assertSame([200, 429], $this->burst($limit, 2));
        self::assertSame(['retry-after' => '2'], $this->refusal($limit)->getHeaders());
        $this->clock->advance(2);
        self::assertSame([200, 200, 429], $this->burst($limit, 3));
    }

    public function testATokenBucketAllowsABurstThenASteadyRate(): void
    {
        $limit = new RateLimit(limit: 10, seconds: 5, strategy: RateLimitStrategy::TokenBucket, clock: $this->clock); // 2 a second

        self::assertSame([...array_fill(0, 10, 200), 429], $this->burst($limit, 11));
        self::assertSame(['retry-after' => '1'], $this->refusal($limit)->getHeaders(), 'a token in half a second: 1');
        $this->clock->advance(0.5);
        self::assertSame([200, 429], $this->burst($limit, 2), 'one token back');
        $this->clock->advance(2);
        self::assertSame([200, 200, 200, 200, 429], $this->burst($limit, 5), 'four more');
        $this->clock->advance(60);
        self::assertSame([...array_fill(0, 10, 200), 429], $this->burst($limit, 11), 'never more than the bucket holds');
        self::assertSame(25, $this->handled);
    }

    public function testABucketNeverHoldsMoreThanItsSize(): void
    {
        $limit = new RateLimit(limit: 10, seconds: 5, strategy: RateLimitStrategy::TokenBucket, clock: $this->clock); // 2 a second

        $this->burst($limit, 1);   // 9 left
        $this->clock->advance(1);  // 2 more would make 11
        self::assertSame([...array_fill(0, 10, 200), 429], $this->burst($limit, 11));
    }

    public function testATokenBucketsWaitIsTheTimeToTheNextToken(): void
    {
        $limit = new RateLimit(limit: 1, seconds: 30, strategy: RateLimitStrategy::TokenBucket, clock: $this->clock);

        self::assertSame([200, 429], $this->burst($limit, 2));
        self::assertSame(['retry-after' => '30'], $this->refusal($limit)->getHeaders());
        $this->clock->advance(20);
        self::assertSame(['retry-after' => '10'], $this->refusal($limit)->getHeaders(), 'a refused request takes no token');
        $this->clock->advance(10);
        self::assertSame([200, 429], $this->burst($limit, 2));
    }

    public function testEachAddressHasItsOwnCount(): void
    {
        $limit = new RateLimit(limit: 2, seconds: 60, clock: $this->clock);

        self::assertSame([200, 200, 429], $this->burst($limit, 3, '192.0.2.10'));
        self::assertSame([200, 200, 429], $this->burst($limit, 3, '192.0.2.11'));
        self::assertSame([200, 200, 429], $this->burst($limit, 3, '2001:db8::1'));
    }

    public function testAKeyOfYourOwnOrNoneAtAll(): void
    {
        $limit = new RateLimit(limit: 1, seconds: 60, key: static fn(Request $request): ?string => $request->getUri()->getPath() === '/health' ? null : $request->getHeader('x-api-key'), clock: $this->clock);

        self::assertSame([200, 429], $this->burst($limit, 2, headers: ['x-api-key' => 'one']));
        self::assertSame([200, 429], $this->burst($limit, 2, '192.0.2.99', ['x-api-key' => 'two']), 'by key, not by address');
        self::assertSame([200, 200, 200], $this->burst($limit, 3, path: '/health'), 'null: not counted');
    }

    public function testTheKeysKeptAreBounded(): void
    {
        $limit = new RateLimit(limit: 1, seconds: 60, maxKeys: 2, clock: $this->clock);

        $this->burst($limit, 1, '192.0.2.1');
        $this->burst($limit, 1, '192.0.2.2');
        self::assertSame([429], $this->burst($limit, 1, '192.0.2.1'), 'seen again: now the most recent');
        $this->burst($limit, 1, '192.0.2.3');   // the least recently seen, .2, is dropped
        self::assertSame([429], $this->burst($limit, 1, '192.0.2.1'));
        self::assertSame([429], $this->burst($limit, 1, '192.0.2.3'));
        self::assertSame([200], $this->burst($limit, 1, '192.0.2.2'), 'dropped, so it starts afresh');
    }

    public function testAWindowEndsOnTheSecondEvenBehindALiveOne(): void
    {
        $limit = new RateLimit(limit: 1, seconds: 60, clock: $this->clock);

        $this->burst($limit, 1, '192.0.2.1');                   // .1's window: 0 to 60
        $this->clock->advance(10);
        $this->burst($limit, 1, '192.0.2.2');                   // .2's: 10 to 70
        $this->clock->advance(40);
        $this->burst($limit, 1, '192.0.2.1');                   // refused; .1 is now the most recently seen
        $this->clock->advance(10);
        self::assertSame([200], $this->burst($limit, 1, '192.0.2.1'), 'at 60 a new window');
    }

    public function testKeysWhoseWindowEndedAreForgotten(): void
    {
        $limit = new RateLimit(limit: 1, seconds: 10, maxKeys: 2, clock: $this->clock);

        $this->burst($limit, 1, '192.0.2.1');
        $this->burst($limit, 1, '192.0.2.2');
        $this->clock->advance(5);
        $this->burst($limit, 1, '192.0.2.2'); // refused; .1 is now the least recently seen
        $this->clock->advance(5);             // .1's window has ended; .2's too
        $this->burst($limit, 1, '192.0.2.3');
        $this->burst($limit, 1, '192.0.2.4');
        self::assertSame([429], $this->burst($limit, 1, '192.0.2.3'), 'room was made by forgetting, not by dropping .3');

        $long = new RateLimit(limit: 5, seconds: 10, maxKeys: 100, clock: $this->clock);
        $this->burst($long, 1, '192.0.2.1');
        $this->burst($long, 1, '192.0.2.2');
        self::assertSame(2, $long->keys());
        $this->clock->advance(10);
        $this->burst($long, 1, '192.0.2.3');
        self::assertSame(1, $long->keys(), 'the ended windows let go');
    }

    public function testLimitsAboveZero(): void
    {
        foreach ([[0, 60, 1], [1, 0, 1], [1, -1.5, 1], [1, 60, 0]] as [$count, $seconds, $keys]) {
            try {
                new RateLimit($count, $seconds, maxKeys: $keys);
                self::fail("accepted {$count} in {$seconds} s, {$keys} keys");
            } catch (InvalidArgumentException $error) {
                self::assertSame('a rate limit\'s limit, seconds and number of keys are above 0', $error->getMessage());
            }
        }
        self::assertInstanceOf(RateLimit::class, new RateLimit(1, 0.25, maxKeys: 1));
    }

    /**
     * @param array<non-empty-string, string> $headers
     *
     * @return list<int> the statuses
     */
    private function burst(RateLimit $limit, int $requests, string $ip = '192.0.2.10', array $headers = [], string $path = '/'): array
    {
        $statuses = [];
        for ($i = 0; $i < $requests; $i++) {
            try {
                $statuses[] = $this->send($limit, $ip, $headers, $path)->getStatus();
            } catch (HttpErrorException $error) {
                $statuses[] = $error->getStatus();
            }
        }

        return $statuses;
    }

    private function refusal(RateLimit $limit): HttpErrorException
    {
        try {
            $this->send($limit, '192.0.2.10', [], '/');
        } catch (HttpErrorException $error) {
            return $error;
        }
        self::fail('not refused');
    }

    /** @param array<non-empty-string, string> $headers */
    private function send(RateLimit $limit, string $ip, array $headers, string $path): Response
    {
        $request = new Request(TestClient::make($ip), 'GET', Uri::parse("http://example.org{$path}"), $headers);

        return $limit->handleRequest($request, new ClosureRequestHandler(function (): Response {
            ++$this->handled;

            return new Response(200);
        }));
    }
}
