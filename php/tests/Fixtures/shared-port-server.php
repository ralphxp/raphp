<?php

declare(strict_types=1);

/**
 * A process that serves HTTP on the listening socket it inherited on descriptor 4 (plan P10.5): every answer names
 * its pid. Started by `SharedPortTest` through the process spawner; it ignores its RPC channel (descriptor 3) and ends
 * on SIGTERM, which the kernel also sends when its parent dies (so a test run that is killed leaves none behind).
 */

use Psr\Log\NullLogger;
use Raphp\Http\Server\ClosureRequestHandler;
use Raphp\Http\Server\Response;
use Raphp\Http\Server\Server;
use Raphp\Process\OrphanGuard;
use Raphp\Socket\InheritedListener;
use Revolt\EventLoop;

require __DIR__ . '/../../../vendor/autoload.php';

$parent = 0;
foreach ((array) ($_SERVER['argv'] ?? []) as $argument) {
    if (is_string($argument) && str_starts_with($argument, '--parent-pid=')) {
        $parent = (int) substr($argument, strlen('--parent-pid='));
    }
}
if (!(new OrphanGuard())->protect($parent)) {
    exit(OrphanGuard::EXIT_PARENT_MISMATCH);
}

EventLoop::queue(static function (): void {
    $server = new Server(new NullLogger());
    $server->adopt(InheritedListener::open(4));
    $server->start(new ClosureRequestHandler(static fn(): Response => new Response(200, [], 'child ' . getmypid())));
    fwrite(STDOUT, "READY\n");
    if (!\defined('SIGTERM')) {
        return; // Windows: the test ends it with proc_terminate()
    }
    EventLoop::unreference(EventLoop::onSignal(SIGTERM, static function () use ($server): void {
        $server->stop(0.5);
        EventLoop::getDriver()->stop();
    }));
});
EventLoop::run();
