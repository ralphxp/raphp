<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\NullLogger;
use Raphp\Core\Kernel;
use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\MemoryHandler;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Supervisor\RestartPolicy;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;
use Raphp\Supervisor\WorkerEvent;
use Raphp\Supervisor\WorkerEventType;
use Raphp\Tests\Support\ShimFixture;
use Raphp\Tests\Support\WorkerFixture;
use Raphp\Tests\Ui\Fixture\CounterScreen;
use Raphp\Ui\Application;
use Raphp\Ui\Ffi\Shim;
use RuntimeException;

/**
 * The done-when of plan P4.5: the shutdown order of D47, with the real shim and a real worker process.
 *
 * The UI's hook runs first, so the window is gone before anything else happens; then the supervisor stops the
 * workers in order (draining, `bye`, exit). Checked three ways: when the first worker event of the shutdown is
 * published the shim is already closed; in the log, "the UI is closed" comes before the first "draining"; and the
 * worker process has ended by the time `run()` returns, with exit code 0.
 */
#[Group('slow')]
final class ApplicationShutdownTest extends TestCase
{
    public function testTheUiClosesFirstAndTheWorkersDrainAfter(): void
    {
        $logs = new MemoryHandler();
        $logger = new Logger('test', [$logs]);
        $shim = ShimFixture::library()->start();
        $events = new class ($shim) implements EventDispatcherInterface {
            /** @var list<array{WorkerEventType, bool}> each worker event, and whether the shim was closed then */
            public array $seen = [];

            public function __construct(private readonly Shim $shim) {}

            public function dispatch(object $event): object
            {
                if ($event instanceof WorkerEvent) {
                    $this->seen[] = [$event->type, $this->shim->isClosed()];
                }

                return $event;
            }
        };

        $supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), new NullLogger()), $logger, $events);
        $supervisor->register(new WorkerDefinition(
            'main',
            (new SelfCommand())->resolve(WorkerFixture::script('worker.php')),
            restart: new RestartPolicy(0.02, 0.2, 5, 60.0),
        ));
        $kernel = new Kernel($logger, 10.0, static function (int $code): never {
            throw new RuntimeException("force exit {$code} must not happen in this test");
        });
        $app = new Application($kernel, $shim, $logger, $supervisor);
        $app->open(new CounterScreen());
        $pids = [];

        $exit = $app->run(static function (Application $app) use ($supervisor, &$pids): void {
            $supervisor->awaitReady('main');
            $pids = array_values($supervisor->pids('main'));
            $app->quit();
        });

        self::assertSame(0, $exit);
        self::assertTrue($shim->isClosed());
        self::assertCount(1, $pids);
        self::assertFalse(WorkerFixture::isAlive($pids[0]), 'the worker has ended by the time run() returns');

        // 1. When the shutdown's first worker event was published, the shim was already closed.
        $shutdown = array_values(array_filter($events->seen, static fn(array $seen): bool => in_array($seen[0], [WorkerEventType::Draining, WorkerEventType::Terminating, WorkerEventType::Killing, WorkerEventType::Exited], true)));
        self::assertNotSame([], $shutdown);
        self::assertSame(WorkerEventType::Draining, $shutdown[0][0], 'the workers drain first: no signal was needed');
        self::assertTrue($shutdown[0][1], 'the UI was closed before the workers began to drain');
        self::assertContains(WorkerEventType::Exited, array_column($shutdown, 0));
        self::assertNotContains(WorkerEventType::Killing, array_column($shutdown, 0), 'an orderly stop, not a kill');

        // 2. The same order in the log.
        $messages = array_map(static fn($record): string => $record->message . ' ' . json_encode($record->context['type'] ?? null), $logs->getRecords());
        $uiClosed = array_search('the UI is closed null', $messages, true);
        $draining = array_search('worker event "draining"', $messages, true);
        self::assertIsInt($uiClosed, 'logged: ' . implode(' | ', $messages));
        self::assertIsInt($draining, 'logged: ' . implode(' | ', $messages));
        self::assertLessThan($draining, $uiClosed);
    }
}
