<?php

declare(strict_types=1);

namespace Raphp\Tests\Examples;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

use function Raphp\Async\delay;

use Raphp\Core\Kernel;
use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\MemoryHandler;
use Raphp\Examples\HelloGui\FilesScreen;
use Raphp\Examples\HelloGui\FilesState;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Supervisor\RestartPolicy;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;
use Raphp\Tests\Support\ShimFixture;
use Raphp\Ui\Application;
use Raphp\Ui\Ffi\Shim;
use Raphp\Ui\Ffi\ShimEvent;
use Raphp\Ui\Screen\ScreenState;
use Raphp\Ui\Widget\Button;
use Raphp\Ui\Window;
use Raphp\Ui\WorkerClient;
use Revolt\EventLoop;
use RuntimeException;

/**
 * `examples/hello-gui` (plan P4.8) with the headless shim and its real worker process: the scenario of the live
 * done-when, automated. The window's responsiveness is measured as the master's event loop: a 10 ms timer must
 * keep ticking while the worker scans.
 */
#[Group('slow')]
final class HelloGuiTest extends TestCase
{
    private const int FILES = 3_000;

    private string $folder = '';

    private Shim $shim;

    private MemoryHandler $logs;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/raphp-hello-gui-' . bin2hex(random_bytes(4));
        for ($i = 0; $i < self::FILES; ++$i) {
            $dir = sprintf('%s/d%02d/e%02d', $this->folder, intdiv($i, 300), intdiv($i, 30) % 10);
            if (!is_dir($dir)) {
                mkdir($dir, 0o755, true);
            }
            file_put_contents("{$dir}/f{$i}.txt", str_repeat('x', 10));
        }
        $this->shim = ShimFixture::library()->start();
        $this->logs = new MemoryHandler();
    }

    protected function tearDown(): void
    {
        if (isset($this->shim)) { // unset when setUp skipped the test (no shim built)
            $this->shim->close();
        }
        exec('rm -rf ' . escapeshellarg($this->folder));
    }

    public function testScanCancelCrashAndScanAgainWhileTheWindowStaysAndTheLoopKeepsTicking(): void
    {
        $logger = new Logger('test', [$this->logs]);
        $supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), new NullLogger()), $logger);
        $supervisor->register(new WorkerDefinition('files', (new SelfCommand())->resolve(dirname(__DIR__, 3) . '/examples/hello-gui/worker.php'), restart: new RestartPolicy(initialDelay: 0.2)));
        $kernel = new Kernel($logger, 10.0, static function (int $code): never {
            throw new RuntimeException("force exit {$code} must not happen in this test");
        });
        $app = new Application($kernel, $this->shim, $logger, $supervisor);
        $window = $app->open(new FilesScreen(new WorkerClient($supervisor, 'files'), $app->currentTheme(), $this->folder, paceMs: 20), new Window(width: 560, height: 320));
        $record = [];

        $exit = $app->run(function (Application $app) use ($supervisor, $window, &$record): void {
            $supervisor->awaitReady('files');
            $state = $this->state($app, $window);
            $longest = 0.0;
            $last = hrtime(true);
            $ticker = EventLoop::repeat(0.01, static function () use (&$last, &$longest): void {
                $now = hrtime(true);
                $longest = max($longest, ($now - $last) / 1e9);
                $last = $now;
            });

            // 1. A whole scan: progress arrives while it runs, and the counts are exact at the end.
            $this->click($app, 'Scan');
            $this->until(static fn(): bool => $state->get()->busy && $state->get()->files > 0);
            $record['progress while busy'] = $state->get()->files;
            $this->until(static fn(): bool => !$state->get()->busy, 20.0);
            $record['stall during a whole scan'] = $longest;
            $record['scan'] = [$state->get()->files, $state->get()->folders, $state->get()->bytes, str_starts_with($state->get()->status, 'Done')];

            // 2. Cancel half way.
            $this->click($app, 'Scan');
            $this->until(static fn(): bool => $state->get()->files > 0);
            $this->click($app, 'Cancel');
            $this->until(static fn(): bool => !$state->get()->busy);
            $record['cancel'] = [$state->get()->status, $state->get()->files < self::FILES];

            // 3. Crash the worker during a scan: the window stays, a new worker comes back. Restarting the worker
            // spawns a process, which blocks the master's loop for a moment (measured 18 to 54 ms in P2B.5): that
            // is reported on its own, not counted as unresponsiveness during work.
            $longest = 0.0;
            $before = array_values($supervisor->pids('files'));
            $this->click($app, 'Scan');
            $this->until(static fn(): bool => $state->get()->files > 0);
            $this->click($app, 'Crash the worker');
            $this->until(static fn(): bool => $state->get()->workerPid !== null, 15.0);
            $record['stall around the restart'] = $longest;
            $record['crash'] = [$state->get()->status, $state->get()->failed, $state->get()->workerPid !== ($before[0] ?? null), $app->windows()];

            // 4. The new worker scans as the old one did.
            $longest = 0.0;
            $this->click($app, 'Scan');
            $this->until(static fn(): bool => $state->get()->busy);
            $this->until(static fn(): bool => !$state->get()->busy, 20.0);
            $record['after restart'] = [$state->get()->files, str_starts_with($state->get()->status, 'Done')];

            EventLoop::cancel($ticker);
            $record['stall during the scan after the restart'] = $longest;
            $app->quit();
        });

        self::assertSame(0, $exit, $this->logged());
        self::assertGreaterThan(0, $record['progress while busy']);
        self::assertSame([self::FILES, 110, self::FILES * 10, true], $record['scan'], 'all files, 10 + 100 folders, every byte');
        self::assertSame(['Cancelled. The counts are as far as the scan got.', true], $record['cancel']);
        self::assertSame(['A new worker is running. The window never closed.', false, true, [$window]], $record['crash']);
        self::assertSame([self::FILES, true], $record['after restart']);
        self::assertLessThan(0.05, $record['stall during a whole scan'], 'the master\'s loop kept ticking while the worker scanned');
        self::assertLessThan(0.05, $record['stall during the scan after the restart'], 'and with the new worker');
        self::assertLessThan(0.25, $record['stall around the restart'], 'a restart spawns a process: a short stall, not a freeze');
    }

    /** @return ScreenState<FilesState> */
    private function state(Application $app, int $window): ScreenState
    {
        $state = $app->state($window);
        self::assertNotNull($state);
        self::assertInstanceOf(FilesState::class, $state->get());

        /** @var ScreenState<FilesState> $state */
        return $state;
    }

    /** Clicks the button with this label, as the shim reports a click. */
    private function click(Application $app, string $label): void
    {
        for ($id = 1; $id < 100; ++$id) {
            $widget = $app->widget($id);
            if ($widget instanceof Button && $widget->label === $label) {
                $app->onShimEvent(new ShimEvent('click', ['type' => 'click', 'window' => 1, 'widget' => $id, 'button' => 'left']));
                delay(0.01);

                return;
            }
        }
        self::fail("no button {$label}");
    }

    /**
     * @param \Closure(): bool $condition
     */
    private function until(\Closure $condition, float $seconds = 10.0): void
    {
        $deadline = hrtime(true) + (int) ($seconds * 1e9);
        while (!$condition()) {
            if (hrtime(true) > $deadline) {
                self::fail('waited too long');
            }
            delay(0.005);
        }
    }

    private function logged(): string
    {
        return implode(' | ', array_map(static function ($record): string {
            $exception = $record->context['exception'] ?? null;

            return $record->message . ($exception instanceof \Throwable ? ': ' . $exception->getMessage() : '');
        }, $this->logs->getRecords()));
    }
}
