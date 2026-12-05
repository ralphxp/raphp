<?php

declare(strict_types=1);

namespace Raphp\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;

use function Raphp\Async\async;
use function Raphp\Async\delay;

use Raphp\Http\HttpProcesses;
use Raphp\Network\SocketNetwork;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\Platform;
use Raphp\Tests\Support\WorkerFixture;

/**
 * Several HTTP processes on one port (plan P10.5b, D96), in both ways of sharing it: they all serve, a crashed one is
 * replaced, a reload drops no request, and a call to the master's compute pool is relayed.
 */
#[Group('slow')]
final class HttpProcessesTest extends AsyncTestCase
{
    private ?HttpProcesses $processes = null;

    private ?Supervisor $workers = null;

    protected function tearDown(): void
    {
        $this->processes?->stop();
        $this->workers?->stop(1.0);
        parent::tearDown();
    }

    /** @return iterable<string, array{bool}> */
    public static function sharing(): iterable
    {
        if (PHP_OS_FAMILY === 'Linux') {
            yield 'SO_REUSEPORT' => [true]; // refused elsewhere: see testSoReusePortIsRefusedOffLinux
        }
        yield 'an inherited listener' => [false];
    }

    #[DataProvider('sharing')]
    public function testEveryProcessServesAndACallReachesTheMastersPool(bool $reusePort): void
    {
        $this->start(3, $reusePort);
        $pids = $this->processes?->pids() ?? [];
        self::assertCount(3, $pids);

        $seen = [];
        // until every process has answered, for up to 10 s: with an inherited listener the process that wakes first
        // accepts, and on a busy machine one may lose a few hundred times in a row
        for ($deadline = microtime(true) + 10.0; count($seen) < 3 && microtime(true) < $deadline;) {
            $seen[(int) $this->get('/pid')] = true;
        }
        ksort($seen);
        $expected = $pids;
        sort($expected);
        self::assertSame($expected, array_keys($seen), 'every process got connections');

        [$httpPid, $computePid] = array_map('intval', explode(' ', $this->get('/compute')));
        self::assertContains($httpPid, $pids);
        self::assertSame(array_values($this->workers?->pids('compute') ?? []), [$computePid], 'answered by the master\'s compute worker');
    }

    #[DataProvider('sharing')]
    public function testACrashedProcessIsReplaced(bool $reusePort): void
    {
        $this->start(2, $reusePort);
        $before = $this->processes?->pids() ?? [];
        try {
            $this->get('/crash');
        } catch (\RuntimeException) {
            // the process died with the request
        }

        self::assertTrue($this->eventually(function () use ($before): bool {
            $now = $this->processes?->pids() ?? [];

            return count($now) === 2 && array_diff($now, $before) !== [];
        }, 10.0), 'a new process took its place');
        for ($i = 0; $i < 20; $i++) {
            self::assertMatchesRegularExpression('/\A\d+\z/', $this->get('/pid'));
        }
    }

    #[DataProvider('sharing')]
    public function testAReloadDropsNoRequest(bool $reusePort): void
    {
        Platform::requireSignals();
        $this->start(2, $reusePort);
        $before = $this->processes?->pids() ?? [];
        /** @var \ArrayObject<int, string> $failures */
        $failures = new \ArrayObject();
        /** @var \ArrayObject<int, string> $answered */
        $answered = new \ArrayObject();
        $running = new \ArrayObject([true]);
        $load = [];
        for ($client = 0; $client < 4; $client++) {
            $load[] = async(function () use ($failures, $answered, $running): void {
                while ($running[0]) {
                    try {
                        $answered[] = $this->get($answered->count() % 5 === 0 ? '/slow' : '/pid');
                    } catch (\Throwable $error) {
                        $failures[] = $error->getMessage();
                    }
                }
            });
        }
        delay(0.3);

        $this->processes?->reload();
        delay(0.5);
        $running[0] = false;
        foreach ($load as $client) {
            $client->await();
        }

        self::assertSame([], $failures->getArrayCopy(), 'no request failed during the reload');
        self::assertGreaterThan(20, $answered->count());
        $after = $this->processes?->pids() ?? [];
        self::assertCount(2, $after);
        self::assertSame([], array_intersect($before, $after), 'every process was replaced');
        self::assertTrue($this->eventually(static fn(): bool => array_filter($before, static fn(int $pid): bool => posix_kill($pid, 0)) === [], 5.0), 'and the old ones ended');
    }

    public function testSoReusePortIsRefusedOffLinux(): void
    {
        if (PHP_OS_FAMILY === 'Linux') {
            self::markTestSkipped('Linux spreads connections by SO_REUSEPORT: there it is the default');
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/only on Linux/');
        new HttpProcesses(new ProcessSpawner(new ChannelFactory(), new NullLogger()), new NullLogger(), ['php'], 'tcp://127.0.0.1:0', 2, reusePort: true);
    }

    private function start(int $processes, bool $reusePort): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('several HTTP processes are not on Windows yet: one process serves there');
        }
        $spawner = new ProcessSpawner(new ChannelFactory(), new NullLogger());
        $this->workers = new Supervisor($spawner, new NullLogger());
        $this->workers->register(new WorkerDefinition('compute', (new SelfCommand())->resolve(WorkerFixture::script('worker.php'))));
        $this->workers->start();
        $this->workers->awaitReady('compute');
        $this->processes = new HttpProcesses($spawner, new NullLogger(), (new SelfCommand())->resolve(WorkerFixture::script('http-processes.php')), 'tcp://127.0.0.1:0', $processes, $this->workers, $reusePort, grace: 3.0);
        $this->processes->start();
    }

    /** One request on a new connection; the body. A connection that ends without an answer is a RuntimeException. */
    private function get(string $path): string
    {
        $socket = (new SocketNetwork())->connect('tcp://' . $this->processes?->address(), timeout: 5.0);
        $socket->write("GET {$path} HTTP/1.1\r\nHost: a\r\nConnection: close\r\n\r\n");
        $answer = '';
        while (($chunk = $socket->read()) !== null) {
            $answer .= $chunk;
        }
        if (!str_starts_with($answer, 'HTTP/1.1 200 ')) {
            throw new \RuntimeException("no answer to {$path}: " . json_encode($answer));
        }

        return substr($answer, (int) strpos($answer, "\r\n\r\n") + 4);
    }
}
