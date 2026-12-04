<?php

declare(strict_types=1);

namespace Raphp\Http\Server;

use Raphp\Socket\SocketAddress;
use Raphp\Socket\TlsInfo;

/** The connection a request came on: its addresses, its TLS, and an id unique in this process. */
final readonly class Client
{
    public function __construct(
        private int $id,
        private SocketAddress $remoteAddress,
        private SocketAddress $localAddress,
        private ?TlsInfo $tlsInfo = null,
    ) {}

    public function getId(): int
    {
        return $this->id;
    }

    public function getRemoteAddress(): SocketAddress
    {
        return $this->remoteAddress;
    }

    public function getLocalAddress(): SocketAddress
    {
        return $this->localAddress;
    }

    /** What TLS agreed on; null for a connection in the clear. */
    public function getTlsInfo(): ?TlsInfo
    {
        return $this->tlsInfo;
    }
}
