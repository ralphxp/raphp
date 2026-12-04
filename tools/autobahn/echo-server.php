<?php

declare(strict_types=1);

/**
 * The server Autobahn's fuzzing client tests (plan P10.7): Raphp's WebSocket server echoing every message, on
 * 127.0.0.1:<port> (9002 by default). Ends on SIGTERM.
 *
 *   php tools/autobahn/echo-server.php [--port=9002]
 */

use Psr\Log\NullLogger;
use Raphp\Http\HttpServer;
use Raphp\WebSocket\WebSocketClient;
use Raphp\WebSocket\WebSocketEndpoint;
use Raphp\WebSocket\WebSocketLimits;
use Revolt\EventLoop;

require __DIR__ . '/../../vendor/autoload.php';

$port = (int) (getopt('', ['port:'])['port'] ?? 9002);
EventLoop::queue(static function () use ($port): void {
    // Autobahn's cases send messages of up to 16 MiB, and fast: the limits are raised for them
    $limits = new WebSocketLimits(messageBytes: 32 << 20, bytesPerSecond: 1 << 30, framesPerSecond: 1_000_000);
    $server = new HttpServer(new NullLogger());
    $server->websocket('/', new WebSocketEndpoint(new NullLogger(), static function (WebSocketClient $client): void {
        while (($message = $client->receive()) !== null) {
            $message->isBinary() ? $client->sendBinary($message->buffer()) : $client->sendText($message->buffer());
        }
    }, limits: $limits));
    $server->expose("127.0.0.1:{$port}");
    $server->start();
    fwrite(STDOUT, "READY\n");
    EventLoop::unreference(EventLoop::onSignal(SIGTERM, static function () use ($server): void {
        $server->stop();
        EventLoop::getDriver()->stop();
    }));
});
EventLoop::run();
