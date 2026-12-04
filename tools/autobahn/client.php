<?php

declare(strict_types=1);

/**
 * Raphp's WebSocket client through the cases of Autobahn's fuzzing server (plan P10.7): it asks how many cases there
 * are, runs each (echoing what the server sends), then asks the server to write its report.
 *
 *   php tools/autobahn/client.php [--url=ws://127.0.0.1:9001]
 */

use Raphp\WebSocket\WebSocketConnector;
use Raphp\WebSocket\WebSocketLimits;
use Revolt\EventLoop;

require __DIR__ . '/../../vendor/autoload.php';

$url = (string) (getopt('', ['url:'])['url'] ?? 'ws://127.0.0.1:9001');
EventLoop::queue(static function () use ($url): void {
    $connector = new WebSocketConnector(new WebSocketLimits(messageBytes: 32 << 20, bytesPerSecond: 1 << 30, framesPerSecond: 1_000_000));
    $count = (int) ($connector->connect("{$url}/getCaseCount")->receive()?->buffer() ?? 0);
    fwrite(STDOUT, "{$count} cases\n");
    for ($case = 1; $case <= $count; $case++) {
        try {
            $connection = $connector->connect("{$url}/runCase?case={$case}&agent=raphp");
            while (($message = $connection->receive()) !== null) {
                $message->isBinary() ? $connection->sendBinary($message->buffer()) : $connection->sendText($message->buffer());
            }
        } catch (\Throwable $error) {
            // a case may end the connection in a way that fails a send: the report says whether that was right
        }
    }
    $connector->connect("{$url}/updateReports?agent=raphp")->close();
    fwrite(STDOUT, "reports written\n");
});
EventLoop::run();
