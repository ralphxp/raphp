<?php

declare(strict_types=1);

namespace Raphp\Tests\Auth;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;

use function Raphp\Async\async;
use function Raphp\Async\await;
use function Raphp\Async\delay;

use Raphp\Async\TimeoutCancellation;
use Raphp\Auth\Authenticator;
use Raphp\Auth\LoginResult;
use Raphp\Auth\PasswordHasher;
use Raphp\Auth\SodiumPasswordHasher;
use Raphp\Auth\WorkerPasswordHasher;
use Raphp\Http\Server\ClosureRequestHandler;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Http\Sessions;
use Raphp\Http\Uri;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\TestClient;
use Raphp\Tests\Support\WorkerFixture;
use Revolt\EventLoop;

/**
 * Passwords hashed in a worker process (plan P9.6): logins under load leave the event loop free, while the same
 * logins hashed in-process stall it (the control, so the check can see a stall at all).
 */
#[Group('slow')]
final class WorkerPasswordHasherTest extends AsyncTestCase
{
    private Supervisor $supervisor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), new NullLogger()), new NullLogger());
        $this->supervisor->register(new WorkerDefinition('passwords', (new SelfCommand())->resolve(WorkerFixture::script('password-worker.php')), pool: 2));
        $this->supervisor->start();
        $this->supervisor->awaitReady('passwords', new TimeoutCancellation(15.0));
    }

    protected function tearDown(): void
    {
        $this->supervisor->stop(0.5);
        parent::tearDown();
    }

    public function testTheWorkerHashesAndChecks(): void
    {
        $hasher = new WorkerPasswordHasher($this->supervisor, 'passwords');
        $hash = $hasher->hash('correct horse');

        self::assertStringStartsWith('$argon2id$v=19$m=65536,t=2,p=1$', $hash, 'the worker\'s settings');
        self::assertTrue($hasher->verify($hash, 'correct horse'));
        self::assertFalse($hasher->verify($hash, 'wrong'));
        self::assertFalse($hasher->verify('not a hash', 'correct horse'));
        self::assertFalse($hasher->needsRehash($hash));
        self::assertTrue((new SodiumPasswordHasher(1, 8192))->verify((new SodiumPasswordHasher(1, 8192))->hash('x'), 'x'));
        self::assertFalse($hasher->verify($hash, str_repeat('x', PasswordHasher::MAX_BYTES + 1)), 'too long: refused before the call');
        $this->expectExceptionObject(new InvalidArgumentException('a password is 1 to 4096 bytes long'));
        $hasher->hash('');
    }

    public function testLoginsUnderLoadDoNotStallTheLoop(): void
    {
        $worker = new WorkerPasswordHasher($this->supervisor, 'passwords');
        $users = new TestUsers([new TestUser('7', 'ada@example.org', $worker->hash('correct horse'))]);
        $auth = new Authenticator($users, $worker, null);
        self::login($auth, 'nobody@example.org', 'warm up'); // loads the classes and makes the dummy hash
        $logins = [];
        for ($i = 0; $i < 8; $i++) {
            $logins[] = [$i % 3 === 0 ? 'nobody@example.org' : 'ada@example.org', $i % 2 === 0 ? 'correct horse' : 'wrong'];
        }

        [$gap, $results] = self::watch(static fn(): array => await(array_map(
            static fn(array $login): \Raphp\Async\Future => async(static fn(): bool => self::login($auth, ...$login)->succeeded),
            $logins,
        )));

        ksort($results);
        self::assertSame([false, false, true, false, true, false, false, false], $results);
        // one hash on the loop would stop it for 0.2 s; half of that allows for a busy machine
        self::assertLessThan(0.1, $gap, "8 logins of 0.2 s each: the loop waited {$gap} s at most");

        // the control: the same hash in this process stalls the loop for its whole length
        $local = new SodiumPasswordHasher();
        $users->users = [new TestUser('7', 'ada@example.org', $local->hash('correct horse'))];
        [$stalled] = self::watch(static fn(): bool => self::login(new Authenticator($users, $local, null), 'ada@example.org', 'correct horse')->succeeded);
        // (a fixed 0.15 s failed on CI, whose CPU hashes in 0.12 s: the stall is compared with the worker's gap instead)
        self::assertGreaterThan(max(0.05, 2 * $gap), $stalled, "the hash on the loop stopped it {$stalled} s, through the worker {$gap} s");
    }

    /**
     * Runs `$work` while a timer that should tick every millisecond records the longest gap between ticks.
     *
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return array{float, T}
     */
    private static function watch(Closure $work): array
    {
        $last = hrtime(true);
        $longest = 0.0;
        $timer = EventLoop::repeat(0.001, static function () use (&$last, &$longest): void {
            $now = hrtime(true);
            $longest = max($longest, ($now - $last) / 1e9);
            $last = $now;
        });
        try {
            delay(0.01); // the timer is running
            $result = $work();
            delay(0.01); // and ticks after the work, which shows a stall
        } finally {
            EventLoop::cancel($timer);
        }

        return [$longest, $result];
    }

    private static function login(Authenticator $auth, string $login, string $password): LoginResult
    {
        $result = null;
        (new Sessions())->handleRequest(
            new Request(TestClient::make(), 'POST', Uri::parse('http://example.org/login')),
            new ClosureRequestHandler(static function (Request $request) use ($auth, $login, $password, &$result): Response {
                $result = $auth->attempt($request, $login, $password);

                return new Response();
            }),
        );
        self::assertInstanceOf(LoginResult::class, $result);

        return $result;
    }
}
