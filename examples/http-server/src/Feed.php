<?php

declare(strict_types=1);

namespace Raphp\Examples\HttpServer;

use Raphp\Http\Server\Request;
use Raphp\WebSocket\Broadcaster;
use Raphp\WebSocket\WebSocketClient;
use Revolt\EventLoop;

/**
 * The WebSocket feed at `/feed`: every connected page gets a `hello`, then each finished job (`job`) and a `stats`
 * message every second. Sent through a {@see Broadcaster}, so a page that stops reading is dropped, not hoarded for.
 * What a page sends is ignored.
 */
final class Feed
{
    private readonly Broadcaster $broadcaster;

    private ?string $timer = null;

    public function __construct(private readonly Stats $stats)
    {
        $this->broadcaster = new Broadcaster(queueBytes: 256 * 1024);
    }

    /** The endpoint's handler: runs for as long as the connection is open. */
    public function handle(WebSocketClient $client, Request $request): void
    {
        $client->sendText(self::json(['type' => 'hello', 'stats' => $this->stats->snapshot($this->broadcaster->count() + 1)]));
        $this->broadcaster->add($client);
        while ($client->receive() !== null) {
        }
    }

    /** @param array<string, mixed> $job */
    public function job(array $job): void
    {
        $this->broadcaster->sendText(self::json(['type' => 'job'] + $job));
    }

    public function start(): void
    {
        $this->timer ??= EventLoop::unreference(EventLoop::repeat(1.0, function (): void {
            $this->broadcaster->sendText(self::json(['type' => 'stats', 'stats' => $this->stats->snapshot($this->broadcaster->count())]));
        }));
    }

    public function stop(): void
    {
        if ($this->timer !== null) {
            EventLoop::cancel($this->timer);
            $this->timer = null;
        }
    }

    /** @param array<string, mixed> $data */
    private static function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
