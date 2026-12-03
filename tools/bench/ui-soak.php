<?php

/**
 * The UI soak of plan P4.8 (R20): the master's memory under a UI workload, held to the budget of P2.13
 * (docs/BENCHMARKS.md): after warm-up, at most 4 MiB more resident memory and 256 KiB more memory_get_usage() per
 * 45,000 events.
 *
 *   make shim && php tools/bench/ui-soak.php [--events=N] [--library=PATH]
 *
 * The workload runs through the real Application on the headless shim: a screen whose list of labels grows and
 * shrinks every few milliseconds (widgets created, destroyed and changed in the shim, every render diffed), and a
 * real worker streaming progress into a progress bar. An event is one render or one progress report. Exit code 1 if
 * the budget is exceeded.
 */

declare(strict_types=1);

use Psr\Log\NullLogger;

use function Raphp\Async\async;

use Raphp\Async\DeferredCancellation;

use function Raphp\Async\delay;

use Raphp\Core\Kernel;
use Raphp\Error\RequestCancelledException;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;
use Raphp\Ui\Application;
use Raphp\Ui\Ffi\Loader;
use Raphp\Ui\Screen\Screen;
use Raphp\Ui\Screen\ScreenState;
use Raphp\Ui\Widget\Column;
use Raphp\Ui\Widget\Label;
use Raphp\Ui\Widget\ProgressBar;
use Raphp\Ui\Widget\Widget;
use Raphp\Ui\Window;
use Revolt\EventLoop;

require __DIR__ . '/../../vendor/autoload.php';

const TOLERANCE_RSS_KIB = 4 * 1024;
const TOLERANCE_USAGE_BYTES = 256 * 1024;
const MEASURED_EVENTS = 45_000;

$root = dirname(__DIR__, 2);
$library = is_file("{$root}/shim/target/release/libraphp.so") ? "{$root}/shim/target/release/libraphp.so" : "{$root}/shim/target/debug/libraphp.so";
$measured = MEASURED_EVENTS;
foreach (array_slice($argv ?? [], 1) as $argument) {
    if (preg_match('/\A--events=([1-9][0-9]{0,7})\z/', $argument, $match) === 1) {
        $measured = (int) $match[1];
    } elseif (str_starts_with($argument, '--library=')) {
        $library = substr($argument, 10);
    } else {
        fwrite(STDERR, "usage: ui-soak.php [--events=N] [--library=PATH]\n");

        exit(2);
    }
}
$warmup = max(1_000, intdiv($measured, 9));

final readonly class SoakState
{
    public function __construct(public int $tick = 0, public float $progress = 0) {}
}

/**
 * A list that grows from 10 to 40 labels and back, with texts that change: creates, destroys and sets.
 *
 * @implements Screen<SoakState>
 */
final class SoakScreen implements Screen
{
    public int $renders = 0;

    public function initialState(): object
    {
        return new SoakState();
    }

    public function build(ScreenState $state): Widget
    {
        ++$this->renders;
        $now = $state->get();
        $count = 10 + abs(30 - $now->tick % 60);
        $items = [];
        for ($i = 0; $i < $count; ++$i) {
            $items[] = new Label(text: "Item {$i} at tick " . ($now->tick - $now->tick % 7), key: "item-{$i}");
        }

        return new Column(children: [new ProgressBar(value: $now->progress), new Label(text: "tick {$now->tick}"), new Column(children: $items)]);
    }
}

/** @return array{rss: int, anon: int} kilobytes, from /proc/self/status */
function soakResident(): array
{
    $status = (string) file_get_contents('/proc/self/status');
    preg_match('/^VmRSS:\s+(\d+) kB/m', $status, $rss);
    preg_match('/^RssAnon:\s+(\d+) kB/m', $status, $anon);

    return ['rss' => (int) ($rss[1] ?? 0), 'anon' => (int) ($anon[1] ?? 0)];
}

/** @return array{rss: int, anon: int, usage: int, real: int} */
function soakSample(): array
{
    gc_collect_cycles();

    return soakResident() + ['usage' => memory_get_usage(false), 'real' => memory_get_usage(true)];
}

$logger = new NullLogger();
$supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), $logger), $logger);
$supervisor->register(new WorkerDefinition('soak', (new SelfCommand())->resolve(__DIR__ . '/worker.php')));
$shim = (new Loader($logger))->load($library, "{$root}/shim/include/raphp.h")->start();
$app = new Application(new Kernel($logger, 10.0), $shim, $logger, $supervisor);
$screen = new SoakScreen();
$window = $app->open($screen, new Window(width: 400, height: 900));
$report = [];
$failed = false;

$exit = $app->run(static function (Application $app) use ($supervisor, $screen, $window, $warmup, $measured, &$report, &$failed): void {
    $supervisor->awaitReady('soak');
    $state = $app->state($window);
    if ($state === null) {
        throw new RuntimeException('the window has no state');
    }
    $boot = soakSample();
    $progressReports = 0;
    $events = static fn(): int => $screen->renders + $progressReports;

    // The UI side: a change of the list every 3 ms (a render per loop turn at most).
    $ticker = EventLoop::repeat(0.003, static function () use ($state): void {
        $tick = $state->get()->tick ?? 0;
        $state->update(tick: (is_int($tick) ? $tick : 0) + 1);
    });
    // The worker side: a progress stream, restarted whenever it ends, until the measurement is over.
    $stop = new DeferredCancellation();
    $stream = async(static function () use ($supervisor, $state, $stop, &$progressReports): void {
        while (!$stop->isCancelled()) {
            try {
                $supervisor->call('soak', 'stream', ['count' => 2_000, 'pause' => 0.002], onProgress: static function (array $p) use ($state, &$progressReports): void {
                    ++$progressReports;
                    $done = $p['done'] ?? 0;
                    $state->update(progress: (is_int($done) ? $done : 0) / 2_000);
                }, cancellation: $stop->getCancellation());
            } catch (RequestCancelledException) {
                return;
            }
        }
    });

    $started = hrtime(true);
    while ($events() < $warmup) {
        delay(0.05);
    }
    $before = soakSample();
    $at = $events();
    while ($events() - $at < $measured) {
        delay(0.05);
    }
    $after = soakSample();
    $seconds = (hrtime(true) - $started) / 1e9;

    EventLoop::cancel($ticker);
    $stop->cancel();
    $stream->await();

    $growth = [
        'resident' => $after['rss'] - $before['rss'],
        'private resident' => $after['anon'] - $before['anon'],
        'memory_get_usage' => $after['usage'] - $before['usage'],
    ];
    $failed = $growth['resident'] > TOLERANCE_RSS_KIB || $growth['private resident'] > TOLERANCE_RSS_KIB || $growth['memory_get_usage'] > TOLERANCE_USAGE_BYTES;
    $report = [
        'events measured' => $events() - $at,
        'renders' => $screen->renders,
        'progress reports' => $progressReports,
        'seconds' => round($seconds, 1),
        'boot' => $boot,
        'before' => $before,
        'after' => $after,
        'growth' => $growth,
        'tolerance' => ['resident KiB' => TOLERANCE_RSS_KIB, 'memory_get_usage bytes' => TOLERANCE_USAGE_BYTES],
        'verdict' => $failed ? 'FAIL' : 'pass',
    ];
    $app->quit();
});

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";

exit($exit !== 0 ? $exit : ($failed ? 1 : 0));
