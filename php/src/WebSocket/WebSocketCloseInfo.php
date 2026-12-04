<?php

declare(strict_types=1);

namespace Raphp\WebSocket;

/** How a WebSocket connection closed: the code and reason, and whether the other side closed it. */
final readonly class WebSocketCloseInfo
{
    public function __construct(private int $code, private string $reason, private bool $byPeer) {}

    public function getCode(): int
    {
        return $this->code;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    /** True when the other side closed the connection (or it was lost); false when this side did, for whatever cause. */
    public function isByPeer(): bool
    {
        return $this->byPeer;
    }
}
