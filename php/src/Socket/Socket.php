<?php

declare(strict_types=1);

namespace Raphp\Socket;

use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Stream\ReadableStream;
use Raphp\Stream\WritableStream;

/**
 * A connected stream socket (TCP or Unix): read and write it like any stream. `end()` closes the writing side only, so
 * the other side sees the end while this side can still read its answer.
 */
interface Socket extends ReadableStream, WritableStream
{
    /**
     * The next chunk, at most `$limit` bytes; null at the end.
     *
     * @throws CancelledException when the cancellation is requested while it waits
     */
    public function read(?\Amp\Cancellation $cancellation = null, ?int $limit = null): ?string;

    public function getLocalAddress(): SocketAddress;

    public function getRemoteAddress(): SocketAddress;

    /**
     * Does the TLS handshake, with the context the socket was made with (a client connects with one, a listener gives
     * one to every connection it accepts). Returns at once when it is already done.
     *
     * @throws TlsException when the handshake fails or there is no TLS context
     * @throws CancelledException when the cancellation is requested first
     */
    public function setupTls(?Cancellation $cancellation = null): void;

    /** What the handshake agreed on; null before it, or without TLS. */
    public function getTlsInfo(): ?TlsInfo;

    /** Lets the event loop end while this socket still waits. */
    public function unreference(): void;

    public function reference(): void;
}
