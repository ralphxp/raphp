<?php

declare(strict_types=1);

namespace Raphp\Tests\Supervisor;

use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;

use function Raphp\Async\async;
use function Raphp\Async\delay;

use Raphp\Async\TimeoutCancellation;
use Raphp\Error\RpcException;
use Raphp\Error\WorkerUnavailableException;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Supervisor\RestartPolicy;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;
use Raphp\Supervisor\WorkerState;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\Platform;
use Raphp\Tests\Support\WorkerFixture;
use Throwable;

/**
 * Leases (plan P11.2a, D102): one member held for one caller's run of calls, as a transaction needs; real workers.
 */
#[Group('slow')]
final class LeaseTest extends AsyncTestCase
{
    private Supervisor $supervisor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), new NullLogger()), new NullLogger());
    }

    protected function tearDown(): void
    {
        try {
            $this->supervisor->stop(0.5);
        } catch (Throwable) {
            // the test may have stopped it already
        }
        parent::tearDown();
    }

    public function testALeaseHoldsOneMemberAndOtherCallsGoElsewhere(): void
    {
        $this->start(pool: 2);
        $lease = $this->supervisor->lease('db');
        $held = $lease->call('pid');
        self::assertIsInt($held);
        self::assertSame($this->supervisor->pids('db')[$lease->worker()] ?? null, $held);

        $others = [];
        for ($i = 0; $i < 6; $i++) {
            $others[] = $this->supervisor->call('db', 'pid', timeout: 10.0);
            self::assertSame($held, $lease->call('pid'), 'every call of the lease reaches the same process');
        }
        self::assertNotContains($held, $others, 'no other call is routed to the held member');

        $lease->release();
        $after = [];
        for ($i = 0; $i < 4; $i++) {
            $after[] = $this->supervisor->call('db', 'pid', timeout: 10.0);
        }
        self::assertContains($held, $after, 'released, it takes calls again');
        // both members free again at once: the lease's own calls were counted out when they finished
        $both = [$this->supervisor->lease('db', timeout: 1.0), $this->supervisor->lease('db', timeout: 1.0)];
        self::assertNotSame($both[0]->worker(), $both[1]->worker());
        array_map(static fn($lease) => $lease->release(), $both);
    }

    public function testALeaseWaitsForAFreeMemberAndTimesOut(): void
    {
        $this->start(pool: 1);
        $busy = async(fn(): mixed => $this->supervisor->call('db', 'sleep', ['seconds' => 0.3], timeout: 10.0));
        delay(0.05);
        $started = hrtime(true);
        $lease = $this->supervisor->lease('db', timeout: 5.0);
        self::assertGreaterThan(0.15, (hrtime(true) - $started) / 1e9, 'it waits for the call in flight to finish');
        self::assertSame('slept', $busy->await());

        try {
            $this->supervisor->lease('db', timeout: 0.2);
            self::fail('a second lease of a pool of one');
        } catch (WorkerUnavailableException $e) {
            self::assertSame('no "db" worker was free to lease within 0.2 seconds', $e->getMessage());
        }
        $call = async(fn(): mixed => $this->supervisor->call('db', 'pid', timeout: 10.0));
        delay(0.2);
        self::assertFalse($call->isComplete(), 'an ordinary call waits for the lease too');

        unset($lease); // let go: given back
        self::assertIsInt($call->await(new TimeoutCancellation(5.0)));
        $again = $this->supervisor->lease('db', timeout: 1.0);
        $again->release();
        $again->release();
        $this->supervisor->lease('db', timeout: 1.0)->release(); // a second release counted nothing out
        try {
            $again->call('pid');
            self::fail('a call after the release');
        } catch (WorkerUnavailableException $e) {
            self::assertSame('the lease of "db" was released', $e->getMessage());
        }
    }

    public function testALeaseWhoseProcessEndsFailsAndTheNextProcessIsNotInIt(): void
    {
        Platform::requireSignals();
        $this->start(pool: 1);
        $lease = $this->supervisor->lease('db');
        $first = $lease->call('pid');
        try {
            $lease->call('die', timeout: 5.0);
            self::fail('the process died');
        } catch (RpcException) {
        }
        // wait for the replacement to be ready, so that the lease could reach it if it wrongly held on
        $deadline = hrtime(true) + 10 * 1_000_000_000;
        while ((($this->supervisor->pids('db')['db'] ?? $first) === $first || $this->supervisor->states()['db']['db'] !== WorkerState::Ready) && hrtime(true) < $deadline) {
            delay(0.02);
        }
        self::assertNotSame($first, $this->supervisor->pids('db')['db'] ?? $first, 'a new process took its place');
        try {
            $lease->call('pid');
            self::fail('the lease outlived its process');
        } catch (WorkerUnavailableException $e) {
            self::assertSame('the leased worker "db" has ended', $e->getMessage(), 'a pool of one names its member as the pool');
        }
        self::assertNotSame($first, $this->supervisor->call('db', 'pid', timeout: 10.0), 'the new process takes calls');
        $lease->release(); // of a past process: harmless
        self::assertIsInt($this->supervisor->call('db', 'pid', timeout: 10.0));
        $this->supervisor->lease('db', timeout: 1.0)->release();
    }

    public function testStoppingWaitsForTheLease(): void
    {
        $this->start(pool: 1);
        $lease = $this->supervisor->lease('db');
        $stopped = async(fn() => $this->supervisor->stop(5.0));
        delay(0.2);
        self::assertFalse($stopped->isComplete(), 'the stop waits while the lease is held');
        self::assertIsInt($lease->call('pid'), 'and the lease can finish its work');
        $lease->release();
        $stopped->await(new TimeoutCancellation(10.0));
        self::assertSame([], $this->supervisor->pids('db'));
    }

    private function start(int $pool): void
    {
        $this->supervisor->register(new WorkerDefinition(
            'db',
            (new SelfCommand())->resolve(WorkerFixture::script('worker.php')),
            pool: $pool,
            restart: new RestartPolicy(0.02, 0.2, 5, 60.0),
        ));
        $this->supervisor->start();
        $this->supervisor->awaitReady('db', new TimeoutCancellation(15.0));
    }
}
