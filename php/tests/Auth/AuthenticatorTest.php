<?php

declare(strict_types=1);

namespace Raphp\Tests\Auth;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Socket\InternetAddress;
use Closure;
use DateTimeImmutable;
use League\Uri\Http;
use LogicException;
use Raphp\Auth\ApiTokens;
use Raphp\Auth\Authenticatable;
use Raphp\Auth\Authenticator;
use Raphp\Auth\LoginThrottle;
use Raphp\Auth\SodiumPasswordHasher;
use Raphp\Auth\UserProvider;
use Raphp\Http\CsrfProtection;
use Raphp\Http\Session;
use Raphp\Http\Sessions;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\MovableClock;

/**
 * Logging in and out (plan P9.6): the session id renewed at login (fixation refused), the same path for an unknown
 * user and a wrong password, throttling, the guard, bearer tokens and the `next` check.
 */
final class AuthenticatorTest extends AsyncTestCase
{
    private MovableClock $clock;

    private Sessions $sessions;

    private TestUsers $users;

    private RecordingHasher $hasher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MovableClock(new DateTimeImmutable('2026-12-02 12:00:00'));
        $this->sessions = new Sessions(clock: $this->clock);
        $this->hasher = new RecordingHasher();
        $this->users = new TestUsers([
            new TestUser('7', 'ada@example.org', 'plain:correct horse', ApiTokens::hash('rpt_ada')),
            new TestUser('8', 'sso@example.org', null),
        ]);
    }

    public function testALoginLastsForTheFollowingRequestsUntilLogout(): void
    {
        $auth = $this->authenticator();
        [$result, $id] = $this->send(null, static fn(Request $request): mixed => $auth->attempt($request, 'ada@example.org', 'correct horse'));

        self::assertInstanceOf(\Raphp\Auth\LoginResult::class, $result);
        self::assertTrue($result->succeeded);
        self::assertSame('7', $result->user?->authId());
        self::assertFalse($result->throttled());
        self::assertNotNull($id);

        [$user] = $this->send($id, static fn(Request $request): mixed => $auth->user($request)?->authId());
        self::assertSame('7', $user);
        self::assertSame([], $this->send($id, static fn(Request $request): mixed => Session::of($request)->all())[0], 'the user\'s id is hidden from all()');

        [, $after] = $this->send($id, static function (Request $request) use ($auth): void {
            $auth->user($request);
            $auth->logout($request);
            self::assertNull($auth->user($request), 'logged out at once, in this request too');
        });
        self::assertNull($after, 'logging out ends the session and its cookie');
        self::assertNull($this->send($id, static fn(Request $request): mixed => $auth->user($request))[0]);
    }

    public function testSessionFixationIsRefused(): void
    {
        $auth = $this->authenticator();
        // an attacker gets a session id (here: by visiting) and plants it in the victim's browser
        [, $planted] = $this->send(null, static function (Request $request): void {
            Session::of($request)->set('cart', ['book']);
        });
        self::assertNotNull($planted);

        [, $after] = $this->send($planted, static fn(Request $request): mixed => $auth->attempt($request, 'ada@example.org', 'correct horse'));

        self::assertNotNull($after);
        self::assertNotSame($planted, $after, 'the session has a new id after login');
        self::assertNull($this->send($planted, static fn(Request $request): mixed => $auth->user($request))[0], 'the planted id gives nothing');
        self::assertSame('7', $this->send($after, static fn(Request $request): mixed => $auth->user($request)?->authId())[0]);
        self::assertSame(['book'], $this->send($after, static fn(Request $request): mixed => Session::of($request)->get('cart'))[0], 'the values are kept');
    }

    public function testLoginGivesANewCsrfToken(): void
    {
        $auth = $this->authenticator();
        [$before, $id] = $this->send(null, static fn(Request $request): mixed => Session::of($request)->get(CsrfProtection::KEY) ?? self::token($request));
        $id = $this->logIn($auth, new TestUser('7', 'ada@example.org', null), $id);
        [$after] = $this->send($id, static fn(Request $request): mixed => Session::of($request)->get(CsrfProtection::KEY));

        self::assertIsString($before);
        self::assertNull($after, 'the old secret is gone; the next form gets a new one');
    }

    public function testAWrongPasswordAndAnUnknownUserTakeTheSamePath(): void
    {
        $auth = $this->authenticator();
        $paths = [];
        $hashes = 0;
        foreach (['ada@example.org' => 'wrong', 'nobody@example.org' => 'wrong', 'sso@example.org' => 'anything'] as $login => $password) {
            $this->hasher->calls = [];
            [$result] = $this->send(null, static fn(Request $request): mixed => $auth->attempt($request, $login, $password));
            self::assertInstanceOf(\Raphp\Auth\LoginResult::class, $result);
            self::assertFalse($result->succeeded);
            self::assertNull($result->user);
            self::assertFalse($result->throttled());
            $paths[$login] = array_column(array_filter($this->hasher->calls, static fn(array $call): bool => $call[0] === 'verify'), 0);
            $hashes += count(array_filter($this->hasher->calls, static fn(array $call): bool => $call[0] === 'hash'));
        }

        self::assertSame(['ada@example.org' => ['verify'], 'nobody@example.org' => ['verify'], 'sso@example.org' => ['verify']], $paths, 'one password check each');
        self::assertSame(1, $hashes, 'the dummy hash is made once');

        $first = $this->authenticator();
        $this->hasher->calls = [];
        $this->try($first, 'ada@example.org', 'wrong');
        self::assertSame(['hash', 'verify'], array_column($this->hasher->calls, 0), 'the first attempt makes the dummy hash, even for a known user');
    }

    public function testAWrongPasswordAndAnUnknownUserTakeTheSameTime(): void
    {
        $hasher = new SodiumPasswordHasher(2, 16 * 1024 * 1024);
        $users = new TestUsers([new TestUser('7', 'ada@example.org', $hasher->hash('correct horse'))]);
        $auth = new Authenticator($users, $hasher, null);
        $this->send(null, static fn(Request $request): mixed => $auth->attempt($request, 'warm@example.org', 'x')); // makes the dummy hash

        // interleaved, and the fastest of each: load on the machine slows both alike, and only ever adds time
        $times = ['ada@example.org' => [], 'nobody@example.org' => []];
        for ($i = 0; $i < 11; $i++) {
            foreach (array_keys($times) as $login) {
                $start = hrtime(true);
                $this->send(null, static fn(Request $request): mixed => $auth->attempt($request, $login, 'wrong'));
                $times[$login][] = (hrtime(true) - $start) / 1e9;
            }
        }
        $wrongPassword = min(PHP_FLOAT_MAX, ...$times['ada@example.org']);
        $unknownUser = min(PHP_FLOAT_MAX, ...$times['nobody@example.org']);

        self::assertGreaterThan(0.005, $wrongPassword, 'the hash does real work');
        // skipping the hash would make the unknown user about a hundred times faster; a factor of two allows for load
        $ratio = $unknownUser / $wrongPassword;
        self::assertTrue($ratio > 0.5 && $ratio < 2.0, "wrong password {$wrongPassword} s, unknown user {$unknownUser} s");
    }

    public function testThrottlingRefusesWithoutCheckingThePassword(): void
    {
        $auth = $this->authenticator(new LoginThrottle(perAccount: 3, perAddress: 5, window: 60, clock: $this->clock));
        for ($i = 0; $i < 3; $i++) {
            self::assertFalse($this->try($auth, 'ada@example.org', 'wrong')->throttled());
        }
        $this->hasher->calls = [];

        $refused = $this->try($auth, 'ADA@example.org ', 'correct horse');

        self::assertTrue($refused->throttled(), 'even the right password: the account waits');
        self::assertFalse($refused->succeeded);
        self::assertSame(60, $refused->retryAfter);
        self::assertSame([], $this->hasher->calls, 'no password checked');
        self::assertFalse($this->try($auth, 'ada@example.org', 'correct horse', '10.0.0.2')->succeeded, 'from another address too');

        $this->clock->advance(60);
        self::assertTrue($this->try($auth, 'ada@example.org', 'correct horse')->succeeded, 'the window has ended');
        // one address trying many accounts: refused after its fifth failure, whatever the account
        foreach (['a', 'b', 'c', 'd', 'e'] as $account) {
            self::assertFalse($this->try($auth, "{$account}@example.org", 'wrong')->throttled());
        }
        self::assertTrue($this->try($auth, 'f@example.org', 'wrong')->throttled());
        self::assertFalse($this->try($auth, 'f@example.org', 'wrong', '10.0.0.2')->throttled());
    }

    public function testTheLastSecondOfAWaitIsStillRefused(): void
    {
        $auth = $this->authenticator(new LoginThrottle(perAccount: 1, perAddress: 100, window: 60, clock: $this->clock));
        $this->try($auth, 'ada@example.org', 'wrong');
        $this->clock->advance(59);
        $this->hasher->calls = [];

        $refused = $this->try($auth, 'ada@example.org', 'correct horse');

        self::assertSame(1, $refused->retryAfter);
        self::assertFalse($refused->succeeded);
        self::assertSame([], $this->hasher->calls, 'no password checked');
    }

    public function testASuccessClearsTheAccountsFailures(): void
    {
        $auth = $this->authenticator(new LoginThrottle(perAccount: 3, perAddress: 100, window: 60, clock: $this->clock));
        $this->try($auth, 'ada@example.org', 'wrong');
        $this->try($auth, 'ada@example.org', 'wrong');
        self::assertTrue($this->try($auth, 'ada@example.org', 'correct horse')->succeeded);

        $this->try($auth, 'ada@example.org', 'wrong');
        $this->try($auth, 'ada@example.org', 'wrong');

        self::assertFalse($this->try($auth, 'ada@example.org', 'wrong')->throttled(), 'counting again from nothing after the success');
    }

    public function testOnlyAKnownUserWithAPasswordCanLogIn(): void
    {
        // A hasher that accepts anything: even then, nobody and a user without a password are refused.
        $yes = new class implements \Raphp\Auth\PasswordHasher {
            public function hash(string $password): string
            {
                return 'any';
            }

            public function verify(string $hash, string $password): bool
            {
                return true;
            }

            public function needsRehash(string $hash): bool
            {
                return false;
            }
        };
        $auth = new Authenticator($this->users, $yes, null, self::address(...));
        foreach (['nobody@example.org', 'sso@example.org'] as $login) {
            [$result] = $this->send(null, static fn(Request $request): mixed => $auth->attempt($request, $login, 'anything'));
            self::assertInstanceOf(\Raphp\Auth\LoginResult::class, $result);
            self::assertFalse($result->succeeded, $login);
        }
    }

    public function testTheDefaultAddressIsTheConnectionsIp(): void
    {
        $auth = new Authenticator($this->users, $this->hasher, new LoginThrottle(perAccount: 100, perAddress: 1, clock: $this->clock));
        $from = static function (string $ip, int $port): Request {
            assert($port >= 0 && $port <= 65535);
            $client = self::createStub(Client::class);
            $client->method('getRemoteAddress')->willReturn(new InternetAddress($ip, $port));

            return new Request($client, 'POST', Http::new('http://example.org/login'));
        };
        $this->sessions->handleRequest($from('192.0.2.1', 1000), new ClosureRequestHandler(static fn(Request $request): Response => new Response(body: (string) $auth->attempt($request, 'a', 'b')->retryAfter)));

        $retry = static fn(Request $request): string => (string) $auth->attempt($request, 'c', 'd')->retryAfter;
        self::assertSame('900', $this->sessionsBody($from('192.0.2.1', 2000), $retry), 'another port is the same address');
        self::assertSame('0', $this->sessionsBody($from('192.0.2.2', 1000), $retry));
    }

    public function testNoSessionNoLogin(): void
    {
        $auth = $this->authenticator();
        $request = $this->request();

        self::assertNull($auth->user($request), 'no session: nobody, without an error');
        $auth->logout($request);
        try {
            $auth->attempt($request, 'ada@example.org', 'wrong');
            self::fail('a login without a session');
        } catch (LogicException) {
        }
        self::assertSame([], $this->hasher->calls, 'refused before the costly part');
        self::assertSame([], $this->users->lookups);
        $this->expectException(LogicException::class);
        $auth->attempt($request, 'ada@example.org', 'correct horse');
    }

    public function testALoginIsKnownAtOnceInTheSameRequest(): void
    {
        $auth = $this->authenticator();
        $ada = $this->users->users[0];
        [$who] = $this->send(null, static function (Request $request) use ($auth, $ada): mixed {
            $auth->login($request, $ada);

            return $auth->user($request)?->authId();
        });

        self::assertSame('7', $who);
        self::assertSame([], $this->users->lookups, 'not looked up again');
    }

    public function testLogoutEndsTheWholeSession(): void
    {
        $auth = $this->authenticator();
        $id = $this->logIn($auth, $this->users->users[0]);
        $this->send($id, static function (Request $request): void {
            Session::of($request)->set('cart', ['tea']);
        });

        [, $after] = $this->send($id, static function (Request $request) use ($auth): void {
            $auth->logout($request);
        });

        self::assertNull($after);
        self::assertNull($this->send($id, static fn(Request $request): mixed => Session::of($request)->get('cart'))[0], 'nothing of the old session is left');
    }

    public function testABearerTokenWithoutTokenSupportIsNobodyEvenWithASession(): void
    {
        $users = $this->users;
        $plain = new class ($users) implements UserProvider {
            public function __construct(private readonly TestUsers $users) {}

            public function findById(string $id): ?Authenticatable
            {
                return $this->users->findById($id);
            }

            public function findByLogin(string $login): ?Authenticatable
            {
                return $this->users->findByLogin($login);
            }
        };
        $auth = new Authenticator($plain, $this->hasher, null, self::address(...));
        $id = $this->logIn($auth, $this->users->users[0]);
        $who = static fn(Request $request): mixed => $auth->user($request)?->authId();

        self::assertSame('7', $this->send($id, $who)[0]);
        self::assertNull($this->send($id, $who, headers: ['authorization' => 'Bearer rpt_ada'])[0]);
    }

    public function testTheUserIsLookedUpOncePerRequestAndAGoneUserIsNobody(): void
    {
        $auth = $this->authenticator();
        $id = $this->logIn($auth, new TestUser('9', 'gone@example.org', null), null);
        $this->users->lookups = [];

        [$user] = $this->send($id, static fn(Request $request): mixed => [$auth->user($request), $auth->user($request)]);

        self::assertSame([null, null], $user);
        self::assertSame(['id:9'], $this->users->lookups);
    }

    public function testProtectLetsUsersThroughAndSendsOthersToLogIn(): void
    {
        $auth = $this->authenticator();
        $page = $auth->protect(static fn(Request $request): Response => new Response(body: 'hello ' . $auth->user($request)?->authId()), loginPath: '/login');
        $id = $this->logIn($auth, $this->users->users[0], null);

        $redirect = $this->through($page, null, 'GET', 'http://example.org/account?tab=2&x=a%20b');
        self::assertSame(303, $redirect->getStatus());
        self::assertSame('/login?next=%2Faccount%3Ftab%3D2%26x%3Da%2520b', $redirect->getHeader('location'));
        self::assertSame('no-store', $redirect->getHeader('cache-control'));
        self::assertSame(303, $this->through($page, null, 'HEAD')->getStatus());

        $post = $this->through($page, null, 'POST');
        self::assertSame(401, $post->getStatus(), 'a redirect would lose the body');
        self::assertSame('Bearer', $post->getHeader('www-authenticate'));
        self::assertSame("Log in first.\n", self::body($post));
        self::assertSame(401, $this->through($page, null, 'GET', headers: ['authorization' => 'Bearer rpt_wrong'])->getStatus(), 'a program gets 401');

        self::assertSame('hello 7', self::body($this->through($page, $id, 'GET')));
        self::assertSame('hello 7', self::body($this->through($page, null, 'POST', headers: ['authorization' => 'bearer  rpt_ada'])));

        $withQuery = $auth->protect(static fn(): Response => new Response(), loginPath: '/login?lang=fr');
        self::assertSame('/login?lang=fr&next=%2F', $this->through($withQuery, null, 'GET', 'http://example.org/')->getHeader('location'));
        $api = (new Authenticator(new class implements UserProvider {
            public function findById(string $id): ?Authenticatable
            {
                return null;
            }

            public function findByLogin(string $login): ?Authenticatable
            {
                return null;
            }
        }, $this->hasher))->protect(static fn(): Response => new Response());
        $refused = $this->through($api, null, 'GET');
        self::assertSame(401, $refused->getStatus(), 'no login path: 401');
        self::assertNull($refused->getHeader('www-authenticate'), 'no tokens: no Bearer challenge');
    }

    public function testTheGuardMiddleware(): void
    {
        $auth = $this->authenticator();
        $guard = $auth->guard('/login');
        $handler = new ClosureRequestHandler(static fn(): Response => new Response(body: 'in'));
        $id = $this->logIn($auth, $this->users->users[0], null);

        $out = $this->sessions->handleRequest($this->request(), new ClosureRequestHandler(static fn(Request $request): Response => $guard->handleRequest($request, $handler)));
        $in = $this->sessions->handleRequest($this->request(cookie: "session={$id}"), new ClosureRequestHandler(static fn(Request $request): Response => $guard->handleRequest($request, $handler)));

        self::assertSame(303, $out->getStatus());
        self::assertSame('in', self::body($in));
    }

    public function testBearerTokens(): void
    {
        $auth = $this->authenticator();
        $id = $this->logIn($auth, new TestUser('8', 'sso@example.org', null), null);
        $who = static fn(Request $request): mixed => $auth->user($request)?->authId();

        self::assertSame('7', $this->send(null, $who, headers: ['authorization' => 'Bearer rpt_ada'])[0]);
        self::assertSame('7', $this->send($id, $who, headers: ['authorization' => 'Bearer rpt_ada'])[0], 'the token wins over the session');
        self::assertNull($this->send($id, $who, headers: ['authorization' => 'Bearer rpt_bad'])[0], 'a bad token is nobody, even with a session');
        self::assertSame('8', $this->send($id, $who, headers: ['authorization' => 'Basic YTpi'])[0], 'another scheme: the session decides');
        self::assertSame('8', $this->send($id, $who, headers: ['authorization' => 'Bearer'])[0], 'no token after Bearer');

        $this->users->lookups = [];
        $this->send(null, $who, headers: ['authorization' => 'Bearer rpt_ada']);
        self::assertSame(['token:' . ApiTokens::hash('rpt_ada')], $this->users->lookups, 'looked up by its hash');
    }

    public function testLocalPath(): void
    {
        self::assertSame('/account?tab=2', Authenticator::localPath('/account?tab=2'));
        self::assertSame('/', Authenticator::localPath('/'));
        foreach ([null, '', 'account', 'https://evil.example/', '//evil.example/', '/\\evil.example', "/a\r\nb", "/a\tb", "/a\x7f"] as $bad) {
            self::assertSame('/home', Authenticator::localPath($bad, '/home'), var_export($bad, true));
        }
    }

    private function authenticator(?LoginThrottle $throttle = null): Authenticator
    {
        return new Authenticator($this->users, $this->hasher, $throttle ?? new LoginThrottle(clock: $this->clock), self::address(...));
    }

    /** Logs `$user` in, in a request with the session `$id`, and returns the session id afterwards. */
    private function logIn(Authenticator $auth, TestUser $user, ?string $id = null): string
    {
        [, $after] = $this->send($id, static function (Request $request) use ($auth, $user): null {
            $auth->login($request, $user);

            return null;
        });
        self::assertNotNull($after);

        return $after;
    }

    private static function address(Request $request): string
    {
        return $request->getHeader('x-test-address') ?? '10.0.0.1';
    }

    private function try(Authenticator $auth, string $login, string $password, string $address = '10.0.0.1'): \Raphp\Auth\LoginResult
    {
        $result = $this->send(null, static fn(Request $request): mixed => $auth->attempt($request, $login, $password), headers: ['x-test-address' => $address])[0];
        self::assertInstanceOf(\Raphp\Auth\LoginResult::class, $result);

        return $result;
    }

    /**
     * One request through the Sessions middleware, with the session cookie `$id`.
     *
     * @param Closure(Request): mixed $handler
     * @param array<non-empty-string, string> $headers
     *
     * @return array{mixed, ?string} what the handler returned, and the session id afterwards (null: none)
     */
    private function send(?string $id, Closure $handler, array $headers = []): array
    {
        $result = null;
        $request = $this->request(cookie: $id === null ? null : "session={$id}", headers: $headers);
        $response = $this->sessions->handleRequest($request, new ClosureRequestHandler(static function (Request $request) use ($handler, &$result): Response {
            $result = $handler($request);

            return new Response();
        }));
        $cookie = $response->getCookie('session');
        $sent = $cookie === null ? $id : $cookie->getValue();

        return [$result, $sent === '' ? null : $sent];
    }

    /**
     * @param non-empty-string $method
     * @param array<non-empty-string, string> $headers
     */
    private function through(\Amp\Http\Server\RequestHandler $handler, ?string $id, string $method, string $url = 'http://example.org/', array $headers = []): Response
    {
        $request = $this->request($url, $id === null ? null : "session={$id}", $method, $headers);

        return $this->sessions->handleRequest($request, $handler);
    }

    /** @param Closure(Request): string $handler */
    private function sessionsBody(Request $request, Closure $handler): string
    {
        return self::body($this->sessions->handleRequest($request, new ClosureRequestHandler(static fn(Request $request): Response => new Response(body: $handler($request)))));
    }

    /**
     * @param non-empty-string $method
     * @param array<non-empty-string, string> $headers
     */
    private function request(string $url = 'http://example.org/', ?string $cookie = null, string $method = 'GET', array $headers = []): Request
    {
        return new Request(self::createStub(Client::class), $method, Http::new($url), $cookie === null ? $headers : [...$headers, 'cookie' => $cookie]);
    }

    private static function token(Request $request): string
    {
        CsrfProtection::token($request);

        $secret = Session::of($request)->get(CsrfProtection::KEY);
        self::assertIsString($secret);

        return $secret;
    }

    private static function body(Response $response): string
    {
        return \Raphp\Stream\buffer($response->getBody());
    }
}
