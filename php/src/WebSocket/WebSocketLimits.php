<?php

declare(strict_types=1);

namespace Raphp\WebSocket;

use InvalidArgumentException;

/**
 * The limits of one side of a WebSocket, a {@see WebSocketEndpoint} (server) or a {@see WebSocketConnector} (client).
 * Sizes are bytes, times seconds.
 *
 * - `messageBytes`: the largest message (and frame) taken from the peer; a larger one closes the connection with 1009.
 * - `heartbeatSeconds`, `missedPings`: a ping every `heartbeatSeconds` while the peer is quiet; after `missedPings`
 *   pings with no answer the peer is taken as gone and the connection closed. A dropped peer is noticed within about
 *   `heartbeatSeconds * (missedPings + 1)`.
 * - `bytesPerSecond`, `framesPerSecond`: past either, reading from the peer pauses until the next second.
 * - `closeSeconds`: how long a close waits for the peer's own close frame.
 */
final readonly class WebSocketLimits
{
    public function __construct(
        public int $messageBytes = 1024 * 1024,
        public int $heartbeatSeconds = 10,
        public int $missedPings = 3,
        public int $bytesPerSecond = 8 * 1024 * 1024,
        public int $framesPerSecond = 10_000,
        public float $closeSeconds = 3.0,
    ) {
        foreach (['messageBytes' => $messageBytes, 'heartbeatSeconds' => $heartbeatSeconds, 'missedPings' => $missedPings, 'bytesPerSecond' => $bytesPerSecond, 'framesPerSecond' => $framesPerSecond] as $name => $value) {
            if ($value < 1) {
                throw new InvalidArgumentException("WebSocketLimits: {$name} must be at least 1");
            }
        }
        if (!is_finite($closeSeconds) || $closeSeconds <= 0) {
            throw new InvalidArgumentException('WebSocketLimits: closeSeconds must be a positive number of seconds');
        }
    }
}
