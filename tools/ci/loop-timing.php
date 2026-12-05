<?php

/**
 * How well the event loop keeps time on this machine (plan P10.13): CI prints it before the tests on macOS and
 * Windows, where timing tests fail by more than a loaded machine explains. Report only; it always exits 0.
 *
 *   php tools/ci/loop-timing.php
 */

declare(strict_types=1);

use Revolt\EventLoop;

require __DIR__ . '/../../vendor/autoload.php';

/** Ticks of a 10 ms repeat in one second, with the loop otherwise idle or also watching a socket. */
function ticks(bool $withSocket): array
{
    $pair = null;
    $watcher = null;
    if ($withSocket) {
        $pair = stream_socket_pair(PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $watcher = $pair === false ? null : EventLoop::onReadable($pair[0], static function (): void {});
    }
    $ticks = 0;
    $gaps = [];
    $last = hrtime(true);
    $timer = EventLoop::repeat(0.01, static function () use (&$ticks, &$gaps, &$last): void {
        $now = hrtime(true);
        $gaps[] = ($now - $last) / 1e6;
        $last = $now;
        ++$ticks;
    });
    $suspension = EventLoop::getSuspension();
    EventLoop::delay(1.0, static fn() => $suspension->resume());
    $suspension->suspend();
    EventLoop::cancel($timer);
    if ($watcher !== null) {
        EventLoop::cancel($watcher);
    }
    sort($gaps);

    return ['ticks' => $ticks, 'gap_ms_median' => round($gaps[intdiv(count($gaps), 2)] ?? 0, 2), 'gap_ms_max' => round(end($gaps) ?: 0, 2)];
}

/** How long a requested sleep or delay really took, in ms. */
function measured(Closure $wait): float
{
    $start = hrtime(true);
    $wait();

    return round((hrtime(true) - $start) / 1e6, 2);
}

$delay = static function (float $seconds): void {
    $suspension = EventLoop::getSuspension();
    EventLoop::delay($seconds, static fn() => $suspension->resume());
    $suspension->suspend();
};

$report = [
    'system' => PHP_OS_FAMILY . ' ' . php_uname('r') . ' ' . php_uname('m'),
    'driver' => EventLoop::getDriver()::class,
    'repeat_10ms_idle' => ticks(false),
    'repeat_10ms_with_socket' => ticks(true),
    'usleep_1ms_x100_ms' => measured(static function (): void {
        for ($i = 0; $i < 100; ++$i) {
            usleep(1000);
        }
    }),
    'delay_50ms_ms' => measured(static fn() => $delay(0.05)),
    'delay_150ms_ms' => measured(static fn() => $delay(0.15)),
];

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
