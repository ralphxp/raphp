<?php

declare(strict_types=1);

namespace Raphp\Socket;

use Closure;
use Raphp\Async\Cancellation;

/** A bound UDP socket: datagrams in and out. */
interface UdpSocket
{
    /**
     * The next datagram and who sent it; null once the socket is closed.
     *
     * @return array{SocketAddress, string}|null
     *
     * @throws PendingAcceptError when another receive() is waiting
     */
    public function receive(?Cancellation $cancellation = null): ?array;

    /** @throws SocketException when the datagram cannot be sent (too large, no route) */
    public function send(SocketAddress $address, string $data): void;

    public function getAddress(): SocketAddress;

    public function close(): void;

    public function isClosed(): bool;

    /** @param Closure(): void $onClose */
    public function onClose(Closure $onClose): void;
}
