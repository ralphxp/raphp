<?php

declare(strict_types=1);

namespace Raphp\Tests\Http;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use League\Uri\Http;
use LogicException;
use PHPUnit\Framework\Attributes\Group;

use function Raphp\Async\async;
use function Raphp\Async\await;
use function Raphp\Async\delay;

use Raphp\Http\Cookies;
use Raphp\Http\MemorySessionStorage;
use Raphp\Http\Session;
use Raphp\Http\SessionException;
use Raphp\Http\Sessions;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\MovableClock;

/**
 * Sessions (plan P9.2): values kept between requests of one browser, no write lost between concurrent requests, an
 * unknown, idle, too old or replaced id refused, the size limit, the cookie and cache headers, and the memory bound.
 */
final class SessionsTest extends AsyncTestCase
{
    private MovableClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MovableClock(new DateTimeImmutable('2026-12-02 12:00:00'));
    }

    public function testAValueSetInOneRequestIsThereInTheNext(): void
    {
        $sessions = $this->sessions();

        [$first, $id] = $this->call($sessions, null, static function (Session $session): mixed {
            $before = $session->get('name', 'nobody');
            $session->set('name', 'Ada');

            return $before;
        });
        self::assertSame('nobody', $first);
        self::assertNotNull($id);

        [$second] = $this->call($sessions, $id, static fn(Session $session): mixed => [$session->get('name'), $session->has('name'), $session->has('age'), $session->all()]);
        self::assertSame(['Ada', true, false, ['name' => 'Ada']], $second);

        [$third, $same] = $this->call($sessions, $id, static function (Session $session): mixed {
            $session->remove('name');

            return $session->all();
        });
        self::assertSame([], $third);
        self::assertNull($same, 'an empty session ends, and its cookie with it');
        self::assertSame([], $this->call($sessions, $id, static fn(Session $session): mixed => $session->all())[0], 'and the id is no longer known');
    }

    public function testNoCookieUntilSomethingIsSet(): void
    {
        $sessions = $this->sessions();
        $response = $this->respond($sessions, null, static fn(Session $session): mixed => $session->get('user'));

        self::assertSame([], $response->getCookies());
        self::assertNull($response->getHeader('cache-control'));
    }

    public function testTheCookieAndTheCacheHeader(): void
    {
        $response = $this->respond($this->sessions(), null, static function (Session $session): void {
            $session->set('a', 1);
        }, headers: ['cache-control' => 'public, max-age=60']);

        $cookie = $response->getCookie('session');
        self::assertNotNull($cookie);
        self::assertMatchesRegularExpression('/\Asession=[A-Za-z0-9_-]{48}; Path=\/; HttpOnly; SameSite=Lax\z/', $cookie->toString());
        self::assertSame('max-age=60, private', $response->getHeader('cache-control'), 'one visitor\'s page: no shared cache');

        $tls = $this->respond(new Sessions(cookies: new Cookies(sameSite: 'Strict'), cookieName: 'sid'), null, static function (Session $session): void {
            $session->set('a', 1);
        }, url: 'https://example.org/');
        self::assertStringEndsWith('; Path=/; Secure; HttpOnly; SameSite=Strict', $tls->getCookie('sid')?->toString() ?? '');
    }

    public function testConcurrentRequestsOfOneSessionLoseNoWrite(): void
    {
        $sessions = $this->sessions();
        [, $id] = $this->call($sessions, null, static function (Session $session): void {
            $session->set('count', 0);
        });

        $increment = fn(): mixed => $this->call($sessions, $id, static function (Session $session): int {
            $count = $session->get('count');
            self::assertIsInt($count);
            delay(0.01); // another request runs meanwhile, if it may
            $session->set('count', $count + 1);

            return $count + 1;
        })[0];
        $results = await([async($increment), async($increment), async($increment), async($increment)]);

        sort($results);
        self::assertSame([1, 2, 3, 4], $results);
        self::assertSame(4, $this->call($sessions, $id, static fn(Session $session): mixed => $session->get('count'))[0]);
    }

    public function testSaveLetsTheNextRequestGoOnAndTheSessionIsReadAfresh(): void
    {
        $sessions = $this->sessions();
        [, $id] = $this->call($sessions, null, static function (Session $session): void {
            $session->set('n', 1);
        });

        $order = [];
        $slow = async(function () use ($sessions, $id, &$order): mixed {
            return $this->call($sessions, $id, static function (Session $session) use (&$order): mixed {
                $session->set('n', 2);
                $session->save();
                $order[] = 'saved';
                delay(0.05);
                $order[] = 'slow reads again';

                return $session->get('n');
            })[0];
        });
        delay(0.01);
        $fast = $this->call($sessions, $id, static function (Session $session) use (&$order): mixed {
            $order[] = 'fast reads';
            $session->set('n', 3);

            return $session->get('n');
        })[0];

        self::assertSame(3, $fast);
        self::assertSame(3, $slow->await(), 'read afresh after save()');
        self::assertSame(['saved', 'fast reads', 'slow reads again'], $order);
    }

    public function testAnIdTheBrowserMadeUpIsNeverTakenUp(): void
    {
        $sessions = $this->sessions();
        $planted = str_repeat('A', 48);

        [$value, $id] = $this->call($sessions, $planted, static function (Session $session): mixed {
            $before = $session->get('user');
            $session->set('user', 'victim');

            return $before;
        });

        self::assertNull($value);
        self::assertNotNull($id);
        self::assertNotSame($planted, $id);
        self::assertNull($this->call($sessions, $planted, static fn(Session $session): mixed => $session->get('user'))[0]);

        $malformed = $this->respond($sessions, 'not-an-id', static fn(Session $session): mixed => $session->get('user'));
        self::assertSame('', $malformed->getCookie('session')?->getValue(), 'a bad cookie is deleted');
    }

    public function testAnIdleSessionEnds(): void
    {
        $sessions = $this->sessions(idleTimeout: 60, maxAge: 3600);
        [, $id] = $this->call($sessions, null, static function (Session $session): void {
            $session->set('user', 'ada');
        });

        $this->clock->advance(59);
        self::assertSame('ada', $this->call($sessions, $id, static fn(Session $session): mixed => $session->get('user'))[0], 'used in time');
        $this->clock->advance(59);
        self::assertSame('ada', $this->call($sessions, $id, static fn(Session $session): mixed => $session->get('user'))[0], 'each use renews it');

        $this->clock->advance(60);
        $ended = $this->respond($sessions, $id, static fn(Session $session): mixed => $session->get('user'));
        self::assertSame('', $ended->getCookie('session')?->getValue(), 'idle too long: ended, and its cookie deleted');
        self::assertNull($this->call($sessions, $id, static fn(Session $session): mixed => $session->get('user'))[0]);
    }

    public function testAnIdleSessionEndsEvenWhenTheStoreStillKeepsIt(): void
    {
        // Another store (files, a database) may keep sessions longer than the idle timeout: the session checks itself.
        $sessions = $this->sessions(idleTimeout: 60, maxAge: 3600, storage: new MemorySessionStorage(lifetime: 3600, clock: $this->clock));
        [, $id] = $this->call($sessions, null, static function (Session $session): void {
            $session->set('user', 'ada');
        });
        $this->clock->advance(59);
        self::assertSame('ada', $this->call($sessions, $id, static fn(Session $session): mixed => $session->get('user'))[0]);

        $this->clock->advance(60);

        self::assertNull($this->call($sessions, $id, static fn(Session $session): mixed => $session->get('user'))[0], 'idle for exactly the timeout: ended');
    }

    public function testASessionInUseStillEndsAtItsMaximumAge(): void
    {
        $sessions = $this->sessions(idleTimeout: 60, maxAge: 150);
        [, $id] = $this->call($sessions, null, static function (Session $session): void {
            $session->set('user', 'ada');
        });
        foreach ([50, 50, 49] as $seconds) {
            $this->clock->advance($seconds);
            self::assertSame('ada', $this->call($sessions, $id, static fn(Session $session): mixed => $session->get('user'))[0]);
        }
        $this->clock->advance(1);
        [$value, $newId] = $this->call($sessions, $id, static function (Session $session): mixed {
            $value = $session->get('user');
            $session->set('user', 'again');

            return $value;
        });

        self::assertNull($value);
        self::assertNotSame($id, $newId, 'a new session has a new id');
    }

    public function testRegenerateMovesTheValuesToANewIdAndTheOldOneStopsWorking(): void
    {
        $sessions = $this->sessions();
        [, $old] = $this->call($sessions, null, static function (Session $session): void {
            $session->set('cart', ['tea']);
        });

        [, $new] = $this->call($sessions, $old, static function (Session $session): void {
            $session->regenerate();
            $session->set('user', 'ada');
        });

        self::assertNotNull($new);
        self::assertNotSame($old, $new);
        self::assertSame(['cart' => ['tea'], 'user' => 'ada'], $this->call($sessions, $new, static fn(Session $session): mixed => $session->all())[0]);
        self::assertSame([], $this->call($sessions, $old, static fn(Session $session): mixed => $session->all())[0]);
    }

    public function testClearEndsTheSession(): void
    {
        $sessions = $this->sessions();
        [, $id] = $this->call($sessions, null, static function (Session $session): void {
            $session->set('user', 'ada');
        });

        $response = $this->respond($sessions, $id, static function (Session $session): void {
            $session->clear();
        });

        self::assertSame('', $response->getCookie('session')?->getValue());
        self::assertSame([], $this->call($sessions, $id, static fn(Session $session): mixed => $session->all())[0]);

        $storage = new MemorySessionStorage(clock: $this->clock);
        $sessions = $this->sessions(storage: $storage);
        [, $id] = $this->call($sessions, null, static function (Session $session): void {
            $session->set('user', 'ada');
            $session->set('cart', ['tea']);
        });
        self::assertSame(1, $storage->count());
        $this->respond($sessions, $id, static function (Session $session): void {
            $session->clear();
        });
        self::assertSame([], $this->call($sessions, $id, static fn(Session $session): mixed => $session->all())[0], 'every value, not only some');
        self::assertSame(0, $storage->count(), 'and nothing is left in the store');

        [$after, $fresh] = $this->call($sessions, $id, static function (Session $session): mixed {
            $session->clear();
            $session->set('user', 'bob');

            return $session->all();
        });
        self::assertSame(['user' => 'bob'], $after);
        self::assertNotSame($id, $fresh);
    }

    public function testNothingIsSavedWhenTheHandlerFails(): void
    {
        $sessions = $this->sessions();
        [, $id] = $this->call($sessions, null, static function (Session $session): void {
            $session->set('n', 1);
        });

        $this->respond($sessions, $id, static function (Session $session): void {
            $session->set('n', 2);
        }, status: 500);
        try {
            $this->call($sessions, $id, static function (Session $session): never {
                $session->set('n', 3);

                throw new LogicException('the handler failed');
            });
            self::fail('the failure went through');
        } catch (LogicException) {
        }

        self::assertSame(1, $this->call($sessions, $id, static fn(Session $session): mixed => $session->get('n'))[0]);
    }

    public function testAFailedHandlerThatKeepsTheSessionDoesNotHoldItsLock(): void
    {
        $sessions = $this->sessions();
        [, $id] = $this->call($sessions, null, static function (Session $session): void {
            $session->set('n', 1);
        });
        /** @var \ArrayObject<int, Session> $kept */
        $kept = new \ArrayObject();
        try {
            $this->call($sessions, $id, static function (Session $session) use ($kept): never {
                $session->set('n', 2);
                $kept[] = $session; // a task started by the handler still holds it

                throw new LogicException('the handler failed');
            });
        } catch (LogicException) {
        }

        $next = async(fn(): mixed => $this->call($sessions, $id, static fn(Session $session): mixed => $session->get('n'))[0]);

        self::assertSame(1, $next->await(new \Raphp\Async\TimeoutCancellation(2.0)), 'the next request of this browser goes on');
        self::assertCount(1, $kept);
    }

    public function testARequestThatDoesNotUseTheSessionSendsNoCookie(): void
    {
        $sessions = $this->sessions();
        [, $id] = $this->call($sessions, null, static function (Session $session): void {
            $session->set('user', 'ada');
        });

        $response = $this->respond($sessions, $id, static function (Session $session): void {});

        self::assertSame([], $response->getCookies(), 'the browser keeps its cookie; nothing to send');
        self::assertNull($response->getHeader('cache-control'), 'and the page may be cached as usual');
    }

    public function testASessionOverItsSizeLimitFailsClearlyAndKeepsWhatItHad(): void
    {
        $sessions = $this->sessions(maxBytes: 1000);
        [, $id] = $this->call($sessions, null, static function (Session $session): void {
            $session->set('small', 'x');
        });

        [$message] = $this->call($sessions, $id, static function (Session $session): ?string {
            try {
                $session->set('big', str_repeat('x', 1000));
            } catch (SessionException $error) {
                return $error->getMessage();
            }

            return null;
        });

        self::assertIsString($message);
        self::assertStringStartsWith('the session would be ', $message);
        self::assertStringContainsString('over its limit of 1000', $message);
        self::assertSame(['small' => 'x'], $this->call($sessions, $id, static fn(Session $session): mixed => $session->all())[0]);
    }

    public function testWithoutTheMiddlewareThereIsNoSession(): void
    {
        try {
            Session::of($this->request());
            self::fail('a session without the middleware');
        } catch (LogicException $error) {
            self::assertStringStartsWith('no session: add the Sessions middleware', $error->getMessage());
        }
    }

    public function testLimitsBelowOneAreRefused(): void
    {
        foreach ([
            static fn() => new Sessions(idleTimeout: 0),
            static fn() => new Sessions(maxAge: 0),
            static fn() => new Sessions(maxBytes: 0),
            static fn() => new MemorySessionStorage(maxSessions: 0),
            static fn() => new MemorySessionStorage(lifetime: 0),
        ] as $i => $make) {
            try {
                $make();
                self::fail("accepted #{$i}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheMemoryStoreKeepsAtMostItsLimitAndDropsTheLeastRecentlyUsed(): void
    {
        $storage = new MemorySessionStorage(maxSessions: 3);
        $sessions = $this->sessions(storage: $storage);
        $ids = [];
        foreach (['a', 'b', 'c'] as $name) {
            $ids[$name] = $this->call($sessions, null, static function (Session $session) use ($name): void {
                $session->set('name', $name);
            })[1];
        }
        $this->call($sessions, $ids['a'], static fn(Session $session): mixed => $session->get('name'));
        $this->call($sessions, null, static function (Session $session): void {
            $session->set('name', 'd');
        });

        self::assertCount(3, $storage);
        self::assertSame('a', $this->call($sessions, $ids['a'], static fn(Session $session): mixed => $session->get('name'))[0]);
        self::assertNull($this->call($sessions, $ids['b'], static fn(Session $session): mixed => $session->get('name'))[0], 'the least recently used went');
    }

    public function testTheMemoryStoreDropsSessionsUnusedForItsLifetime(): void
    {
        $storage = new MemorySessionStorage(lifetime: 60, clock: $this->clock);
        $storage->write('a', ['n' => 1]);
        $this->clock->advance(30);
        $storage->write('b', ['n' => 2]);
        $this->clock->advance(29);
        self::assertSame(['n' => 1], $storage->read('a'), 'used at 59 s: kept for 60 s more');

        $this->clock->advance(31);
        self::assertSame([], $storage->read('b'), 'unused for 60 s');
        self::assertCount(1, $storage);
        $this->clock->advance(28);
        self::assertSame(['n' => 1], $storage->read('a'));
        $this->clock->advance(60);
        $storage->write('c', ['n' => 3]);
        self::assertCount(1, $storage, 'expired ones are swept when another is written');
    }

    #[Group('slow')]
    public function testMemoryStaysFlatWhileSessionsAreMadeFarPastTheLimit(): void
    {
        $sessions = $this->sessions(storage: $storage = new MemorySessionStorage(maxSessions: 2000));
        $make = function (int $count) use ($sessions): void {
            for ($i = 0; $i < $count; ++$i) {
                $this->call($sessions, null, static function (Session $session): void {
                    $session->set('data', str_repeat('x', 1000));
                });
            }
        };
        $make(2000);
        gc_collect_cycles();
        $full = memory_get_usage();
        $make(20_000);
        gc_collect_cycles();

        self::assertCount(2000, $storage);
        self::assertLessThan(256 * 1024, memory_get_usage() - $full, 'ten times the limit made, no more memory held');
    }

    private function sessions(int $idleTimeout = 1800, int $maxAge = 28_800, int $maxBytes = 8192, ?MemorySessionStorage $storage = null): Sessions
    {
        return new Sessions($storage, $idleTimeout, $maxAge, $maxBytes, clock: $this->clock);
    }

    /**
     * One request through the middleware, with the session cookie `$id`.
     *
     * @param Closure(Session): mixed $handler
     *
     * @return array{mixed, ?string} what the handler returned, and the session id the response's cookie carries (null:
     *                               deleted; the sent id when the response sets none)
     */
    private function call(Sessions $sessions, ?string $id, Closure $handler): array
    {
        $result = null;
        $response = $this->respond($sessions, $id, static function (Session $session) use ($handler, &$result): void {
            $result = $handler($session);
        });
        $cookie = $response->getCookie('session');
        $sent = $cookie === null ? $id : $cookie->getValue();

        return [$result, $sent === '' ? null : $sent];
    }

    /**
     * @param Closure(Session): mixed $handler
     * @param array<non-empty-string, string> $headers
     */
    private function respond(Sessions $sessions, ?string $id, Closure $handler, int $status = 200, array $headers = [], string $url = 'http://example.org/'): Response
    {
        $request = $this->request($url, $id === null ? null : "session={$id}");

        return $sessions->handleRequest($request, new ClosureRequestHandler(static function (Request $request) use ($handler, $status, $headers): Response {
            $handler(Session::of($request));

            return new Response($status, $headers);
        }));
    }

    private function request(string $url = 'http://example.org/', ?string $cookie = null): Request
    {
        return new Request(self::createStub(Client::class), 'GET', Http::new($url), $cookie === null ? [] : ['cookie' => $cookie]);
    }
}
