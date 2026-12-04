<?php

declare(strict_types=1);

namespace Raphp\Socket;

use Closure;
use Raphp\Async\Cancellation;

/** A listening socket: `accept()` gives the next connection, null once the listener is closed. */
interface ServerSocket
{
    /**
     * Waits for the next connection. With TLS, call `setupTls()` on it: the handshake is not done here, so one slow
     * client cannot hold the others back.
     *
     * @throws PendingAcceptError when another accept() is waiting
     */
    public function accept(?Cancellation $cancellation = null): ?Socket;

    public function getAddress(): SocketAddress;

    public function close(): void;

    public function isClosed(): bool;

    /** @param Closure(): void $onClose */
    public function onClose(Closure $onClose): void;

    public function unreference(): void;

    public function reference(): void;
}
