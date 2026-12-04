<?php

declare(strict_types=1);

/**
 * A process that serves HTTP on the listening socket it inherited on descriptor 4 (plan P10.5): every answer names
 * its pid. Started by `SharedPortTest` through the process spawner; it ignores its RPC channel (descriptor 3) and ends
 * on SIGTERM.
 */

use Psr\Log\NullLogger;
use Raphp\Http\Server\ClosureRequestHandler;
use Raphp\Http\Server\Response;
use Raphp\Http\Server\Server;
use Raphp\Socket\InheritedListener;
use Revolt\EventLoop;

require __DIR__ . '/../../../vendor/autoload.php';

EventLoop::queue(static function (): void {
    $server = new Server(new NullLogger());
    $server->adopt(InheritedListener::open(4));
    $server->start(new ClosureRequestHandler(static fn(): Response => new Response(200, [], 'child ' . getmypid())));
    fwrite(STDOUT, "READY\n");
    EventLoop::unreference(EventLoop::onSignal(SIGTERM, static function () use ($server): void {
        $server->stop(0.5);
        EventLoop::getDriver()->stop();
    }));
});
EventLoop::run();
