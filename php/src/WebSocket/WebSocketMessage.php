<?php

declare(strict_types=1);

namespace Raphp\WebSocket;

/** A whole message received on a WebSocket connection: text (valid UTF-8) or binary. */
final readonly class WebSocketMessage
{
    public function __construct(private string $data, private bool $binary) {}

    public function buffer(): string
    {
        return $this->data;
    }

    public function isBinary(): bool
    {
        return $this->binary;
    }

    public function isText(): bool
    {
        return !$this->binary;
    }
}
