<?php

declare(strict_types=1);

namespace Raphp\Http\Server\Http2;

/**
 * One HTTP/2 frame (RFC 9113 4.1): its type, flags, stream and payload.
 *
 * @internal
 */
final readonly class Frame
{
    public const int DATA = 0x0;

    public const int HEADERS = 0x1;

    public const int PRIORITY = 0x2;

    public const int RST_STREAM = 0x3;

    public const int SETTINGS = 0x4;

    public const int PUSH_PROMISE = 0x5;

    public const int PING = 0x6;

    public const int GOAWAY = 0x7;

    public const int WINDOW_UPDATE = 0x8;

    public const int CONTINUATION = 0x9;

    public const int END_STREAM = 0x1;

    public const int ACK = 0x1;

    public const int END_HEADERS = 0x4;

    public const int PADDED = 0x8;

    public const int PRIORITY_FLAG = 0x20;

    public function __construct(public int $type, public int $flags, public int $stream, public string $payload) {}

    public function has(int $flag): bool
    {
        return ($this->flags & $flag) !== 0;
    }
}
