<?php

declare(strict_types=1);

namespace Raphp\WebSocket\Internal;

use Amp\Websocket\ConstantRateLimit;
use Amp\Websocket\Parser\Rfc6455ParserFactory;
use Amp\Websocket\PeriodicHeartbeatQueue;
use Raphp\WebSocket\WebSocketLimits;

/**
 * Amp's parts for one side of a WebSocket, made from {@see WebSocketLimits}. Their timers run once a second and do not
 * keep the event loop alive.
 *
 * @internal
 */
final class Parts
{
    public static function heartbeat(WebSocketLimits $limits): PeriodicHeartbeatQueue
    {
        return new PeriodicHeartbeatQueue(self::positive($limits->missedPings), self::positive($limits->heartbeatSeconds));
    }

    public static function rateLimit(WebSocketLimits $limits): ConstantRateLimit
    {
        return new ConstantRateLimit(self::positive($limits->bytesPerSecond), self::positive($limits->framesPerSecond));
    }

    /**
     * WebSocketLimits refuses any value below 1; this tells the type checker so.
     *
     * @return positive-int
     */
    private static function positive(int $value): int
    {
        if ($value < 1) {
            throw new \LogicException("a WebSocket limit of {$value} reached Amp");
        }

        return $value;
    }

    public static function parser(WebSocketLimits $limits): Rfc6455ParserFactory
    {
        return new Rfc6455ParserFactory(messageSizeLimit: $limits->messageBytes, frameSizeLimit: $limits->messageBytes);
    }
}
