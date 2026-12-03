<?php

/**
 * Checkpoint 3 (plan, Phase 3): a window with widgets driven directly from PHP, and the measurements the checkpoint
 * asks for. It runs by itself; nobody needs to touch the window, and nobody should while it runs (about 30 s).
 *
 *   make shim && php tools/checkpoint3.php [--out=DIR] [--library=PATH]
 *
 * 1. Pictures: the same widgets drawn by the headless backend (the same drawing code as a window) at scales 1 and 2,
 *    as PNG files. They are not screen captures: GNOME does not let a program capture the screen without asking.
 * 2. A real window (the window backend, on this session): time to the first frame, then an idle window, an animation
 *    the shim runs by itself, and PHP changing the window 60 times a second. For each: frames drawn, frames a
 *    second, time to draw a frame (mean and longest), the CPU of the process, and the calls PHP made into the shim
 *    per frame (not counting the calls this tool makes to read the counters).
 *
 * The numbers are written to DIR/checkpoint3.json, and printed.
 */

declare(strict_types=1);

use Psr\Log\NullLogger;
use Raphp\Ui\Ffi\Library;
use Raphp\Ui\Ffi\Loader;
use Raphp\Ui\Ffi\Shim;
use Raphp\Ui\Ffi\ShimEvent;
use Revolt\EventLoop;

require __DIR__ . '/../vendor/autoload.php';

$library = __DIR__ . '/../shim/target/release/libraphp.so';
$out = sys_get_temp_dir() . '/raphp-checkpoint3';
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--library=')) {
        $library = substr($argument, 10);
    } elseif (str_starts_with($argument, '--out=')) {
        $out = substr($argument, 6);
    } else {
        fwrite(STDERR, "usage: checkpoint3.php [--out=DIR] [--library=PATH]\n");

        exit(2);
    }
}
if (!is_dir($out) && !mkdir($out, 0o755, true)) {
    fwrite(STDERR, "cannot make {$out}\n");

    exit(2);
}

/**
 * A chart for the canvas: bars and a line, moved along by `$phase`.
 *
 * @return list<array<string, mixed>>
 */
function chart(float $phase): array
{
    $ops = [['op' => 'rect', 'x' => 0, 'y' => 0, 'w' => 440, 'h' => 120, 'fill' => '#F6F8FA', 'stroke' => '#D0D7DE', 'radius' => 6]];
    $points = [];
    for ($i = 0; $i < 20; ++$i) {
        $value = 0.5 + 0.4 * sin($phase + $i * 0.45);
        $ops[] = ['op' => 'rect', 'x' => 12 + $i * 21, 'y' => 110 - $value * 90, 'w' => 14, 'h' => $value * 90, 'fill' => '#2F81F766'];
        $points[] = [19 + $i * 21, 110 - (0.5 + 0.35 * cos($phase + $i * 0.3)) * 90];
    }
    $ops[] = ['op' => 'path', 'points' => $points, 'stroke' => '#CF222E', 'line_width' => 2];
    $ops[] = ['op' => 'text', 'x' => 12, 'y' => 6, 'text' => 'Canvas: a chart PHP draws', 'size' => 12, 'fill' => '#57606A'];

    return $ops;
}

/**
 * The window's widgets, as one batch.
 *
 * @return list<array<string, mixed>>
 */
function widgets(): array
{
    $commands = [
        ['op' => 'window.create', 'id' => 1, 'title' => 'Raphp Checkpoint 3', 'width' => 480, 'height' => 460],
        ['op' => 'widget.create', 'id' => 1, 'type' => 'column', 'props' => ['padding' => 16, 'gap' => 10]],
        ['op' => 'widget.create', 'id' => 2, 'type' => 'label', 'props' => ['text' => 'Raphp: a window driven from PHP']],
        ['op' => 'widget.create', 'id' => 3, 'type' => 'row', 'props' => ['gap' => 8]],
        ['op' => 'widget.create', 'id' => 4, 'type' => 'text_input', 'props' => ['text' => 'Ada Lovelace', 'grow' => 1]],
        ['op' => 'widget.create', 'id' => 5, 'type' => 'button', 'props' => ['label' => 'Save']],
        ['op' => 'widget.create', 'id' => 6, 'type' => 'checkbox', 'props' => ['label' => 'Subscribe', 'checked' => true]],
        ['op' => 'widget.create', 'id' => 7, 'type' => 'progress_bar', 'props' => ['value' => 0.6]],
        ['op' => 'widget.create', 'id' => 8, 'type' => 'label', 'props' => ['text' => 'Updates from PHP: 0']],
        ['op' => 'widget.create', 'id' => 9, 'type' => 'canvas', 'props' => ['width' => 440, 'height' => 120, 'ops' => chart(0.0)]],
        ['op' => 'widget.create', 'id' => 10, 'type' => 'scroll_view', 'props' => ['grow' => 1]],
        ['op' => 'widget.create', 'id' => 11, 'type' => 'column'],
        ['op' => 'widget.append', 'parent' => 3, 'child' => 4],
        ['op' => 'widget.append', 'parent' => 3, 'child' => 5],
        ['op' => 'widget.append', 'parent' => 10, 'child' => 11],
    ];
    foreach ([2, 3, 6, 7, 8, 9, 10] as $child) {
        $commands[] = ['op' => 'widget.append', 'parent' => 1, 'child' => $child];
    }
    for ($i = 1; $i <= 12; ++$i) {
        $commands[] = ['op' => 'widget.create', 'id' => 20 + $i, 'type' => 'label', 'props' => ['text' => "List item {$i}"]];
        $commands[] = ['op' => 'widget.append', 'parent' => 11, 'child' => 20 + $i];
    }
    $commands[] = ['op' => 'window.set_root', 'id' => 1, 'widget' => 1];

    return $commands;
}

function png(Shim $shim, string $path): string
{
    $frame = $shim->frame(1);
    $image = imagecreatetruecolor($frame->width, $frame->height);
    for ($y = 0; $y < $frame->height; ++$y) {
        for ($x = 0; $x < $frame->width; ++$x) {
            $offset = ($y * $frame->width + $x) * 4;
            imagesetpixel($image, $x, $y, (ord($frame->pixels[$offset]) << 16) | (ord($frame->pixels[$offset + 1]) << 8) | ord($frame->pixels[$offset + 2]));
        }
    }
    imagepng($image, $path);

    return "{$path} ({$frame->width} x {$frame->height})";
}

$lib = (new Loader(new NullLogger()))->load($library, __DIR__ . '/../shim/include/raphp.h');
$report = ['library' => realpath($library), 'session' => trim((getenv('XDG_CURRENT_DESKTOP') ?: '?') . ' ' . (getenv('XDG_SESSION_TYPE') ?: '?'))];

// ---------------------------------------------------------------- 1. pictures (headless)

echo "== Pictures (the headless backend; the same drawing code as a window) ==\n";
$pictures = [];
foreach ([1, 2] as $scale) {
    $headless = $lib->start(['scale' => $scale]);
    $headless->send(widgets());
    $headless->advance(0);
    $pictures[] = png($headless, "{$out}/checkpoint3-scale{$scale}.png");
    $headless->close();
}
foreach ($pictures as $picture) {
    echo "  {$picture}\n";
}
$report['pictures'] = $pictures;

// ---------------------------------------------------------------- 2. a real window

/** The measurements of the real window; the tool's own reads of the counters are counted and taken off. */
final class Meter
{
    public int $ownCalls = 0;

    public function __construct(private readonly Shim $shim, private readonly Library $library) {}

    /** @return array{requested: int, drawn: int, draw_us: int, draw_us_max: int} */
    public function counters(): array
    {
        $this->ownCalls += 2; // the diagnostics are two calls: the size, then the text
        $windows = $this->shim->diagnostics()['windows'] ?? [];
        $entry = is_array($windows) && is_array($windows['1'] ?? null) ? $windows['1'] : [];
        $read = static fn(string $key): int => is_int($entry[$key] ?? null) ? $entry[$key] : 0;

        return ['requested' => $read('redraws_requested'), 'drawn' => $read('frames_drawn'), 'draw_us' => $read('draw_us_total'), 'draw_us_max' => $read('draw_us_max')];
    }

    /** Calls into the shim, less this meter's own. */
    public function calls(): int
    {
        return $this->library->ffiCalls() - $this->ownCalls;
    }

    public static function cpuMillis(): int
    {
        $usage = getrusage();
        $read = static fn(string $key): int => is_array($usage) && is_int($usage[$key] ?? null) ? $usage[$key] : 0;

        return ($read('ru_utime.tv_sec') + $read('ru_stime.tv_sec')) * 1000 + intdiv($read('ru_utime.tv_usec') + $read('ru_stime.tv_usec'), 1000);
    }
}

/**
 * What happened between two points: frames, rate, drawing time, CPU and calls per frame.
 *
 * @param array{counters: array{requested: int, drawn: int, draw_us: int, draw_us_max: int}, cpu: int, calls: int, at: int|float} $from
 * @param array{counters: array{requested: int, drawn: int, draw_us: int, draw_us_max: int}, cpu: int, calls: int, at: int|float} $to
 *
 * @return array<string, int|float|null>
 */
function between(array $from, array $to): array
{
    $seconds = ($to['at'] - $from['at']) / 1e9;
    $frames = $to['counters']['drawn'] - $from['counters']['drawn'];
    $calls = $to['calls'] - $from['calls'];

    return [
        'seconds' => round($seconds, 3),
        'redraws_requested' => $to['counters']['requested'] - $from['counters']['requested'],
        'frames_drawn' => $frames,
        'frames_per_second' => round($frames / $seconds, 1),
        'draw_ms_mean' => $frames > 0 ? round(($to['counters']['draw_us'] - $from['counters']['draw_us']) / $frames / 1000, 2) : null,
        'cpu_ms' => $to['cpu'] - $from['cpu'],
        'cpu_percent_of_one_core' => round(($to['cpu'] - $from['cpu']) / ($seconds * 10), 1),
        'ffi_calls' => $calls,
        'ffi_calls_per_frame' => $frames > 0 ? round($calls / $frames, 2) : null,
    ];
}

echo "\n== A real window (do not touch it; about 25 seconds) ==\n";
$shim = $lib->start(['backend' => 'window']);
$meter = new Meter($shim, $lib);
$mark = static fn(): array => ['counters' => $meter->counters(), 'cpu' => Meter::cpuMillis(), 'calls' => $meter->calls(), 'at' => hrtime(true)];

/** @var array<int, int|float> $sentAt */
$sentAt = [];
/** @var list<float> $latencies */
$latencies = [];
$lastEventAt = hrtime(true);
$shim->listen(static function (ShimEvent $event) use (&$sentAt, &$latencies, &$lastEventAt): void {
    $lastEventAt = hrtime(true);
    $batch = $event->fields['batch'] ?? null;
    if ($event->type === 'batch.done' && is_int($batch) && isset($sentAt[$batch])) {
        $latencies[] = (hrtime(true) - $sentAt[$batch]) / 1e6;
        unset($sentAt[$batch]);
    }
    if ($event->type === 'error') {
        echo '  error: ' . json_encode($event->fields) . "\n";
    }
});

$started = hrtime(true);
$sentAt[$shim->send(widgets())] = $started;
$firstFrame = null;
$phases = [];

$stage = static function () use (&$stage, $shim, $meter, $mark, &$sentAt, &$latencies, &$lastEventAt, &$firstFrame, &$phases, $started, &$report, $out): void {
    // The first frame, then wait until the window has settled: 2 s with no event.
    if ($firstFrame === null) {
        if ($meter->counters()['drawn'] < 1) {
            EventLoop::delay(0.005, $stage);

            return;
        }
        $firstFrame = round((hrtime(true) - $started) / 1e6, 1);
        echo "  first frame {$firstFrame} ms after the batch was sent (window made, laid out, drawn, shown)\n";
    }
    if ((hrtime(true) - $lastEventAt) / 1e9 < 2.0) {
        EventLoop::delay(0.25, $stage);

        return;
    }

    // Idle: 5 s.
    $from = $mark();
    EventLoop::delay(5.0, static function () use ($shim, $mark, $from, &$phases, &$sentAt, &$latencies, $meter, $firstFrame, &$report, $out): void {
        $phases['idle'] = between($from, $mark());
        echo '  idle:      ' . json_encode($phases['idle']) . "\n";

        // An animation the shim runs alone: an indeterminate progress bar, 1 s to start, 5 s measured.
        $sentAt[$shim->send([['op' => 'widget.set', 'id' => 7, 'props' => ['indeterminate' => true]]])] = hrtime(true);
        EventLoop::delay(1.0, static function () use ($shim, $mark, &$phases, &$sentAt, &$latencies, $meter, $firstFrame, &$report, $out): void {
            $from = $mark();
            EventLoop::delay(5.0, static function () use ($shim, $mark, $from, &$phases, &$sentAt, &$latencies, $meter, $firstFrame, &$report, $out): void {
                $phases['animation_by_the_shim'] = between($from, $mark());
                echo '  animation: ' . json_encode($phases['animation_by_the_shim']) . "\n";
                $sentAt[$shim->send([['op' => 'widget.set', 'id' => 7, 'props' => ['indeterminate' => false, 'value' => 0.6]]])] = hrtime(true);

                // PHP changes the window 60 times a second for 5 s: a label and the canvas's chart.
                $latencies = [];
                $from = $mark();
                $count = 0;
                $ticker = EventLoop::repeat(1 / 60, static function () use ($shim, &$count, &$sentAt): void {
                    ++$count;
                    $sentAt[$shim->send([
                        ['op' => 'widget.set', 'id' => 8, 'props' => ['text' => "Updates from PHP: {$count}"]],
                        ['op' => 'widget.set', 'id' => 9, 'props' => ['ops' => chart($count / 10)]],
                    ])] = hrtime(true);
                });
                EventLoop::delay(5.0, static function () use ($shim, $mark, $from, $ticker, &$count, &$phases, &$latencies, $meter, $firstFrame, &$report, $out): void {
                    EventLoop::cancel($ticker);
                    $phases['updates_from_php'] = between($from, $mark()) + ['batches_sent' => $count];
                    sort($latencies);
                    $n = count($latencies);
                    $phases['updates_from_php']['batch_latency_ms'] = $n === 0 ? null : [
                        'batches' => $n,
                        'median' => round($latencies[intdiv($n, 2)], 2),
                        'p95' => round($latencies[(int) floor(($n - 1) * 0.95)], 2),
                        'max' => round($latencies[$n - 1], 2),
                    ];
                    echo '  from PHP:  ' . json_encode($phases['updates_from_php']) . "\n";

                    $final = $meter->counters();
                    $report['window'] = [
                        'first_frame_ms' => $firstFrame,
                        'phases' => $phases,
                        'longest_frame_ms' => round($final['draw_us_max'] / 1000, 2),
                        'frames_drawn_in_all' => $final['drawn'],
                    ];
                    echo "  longest frame of the run: {$report['window']['longest_frame_ms']} ms\n";
                    $shim->close();
                    file_put_contents("{$out}/checkpoint3.json", json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
                    echo "\nwritten: {$out}/checkpoint3.json\n";
                });
            });
        });
    });
};
EventLoop::defer($stage);
EventLoop::run();
