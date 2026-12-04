<?php

declare(strict_types=1);

namespace Raphp\Socket;

/** A Unix socket's path. Its string form is the path. */
final readonly class UnixAddress implements SocketAddress
{
    public function __construct(private string $path) {}

    public function getPath(): string
    {
        return $this->path;
    }

    public function toString(): string
    {
        return $this->path;
    }

    public function __toString(): string
    {
        return $this->path;
    }
}
