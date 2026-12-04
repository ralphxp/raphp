<?php

declare(strict_types=1);

namespace Raphp\Http\Server\Internal;

use Closure;
use Raphp\Async\Cancellation;
use Raphp\Socket\Socket;
use Raphp\Socket\SocketAddress;
use Raphp\Socket\TlsInfo;
use Raphp\Stream\ReadsInChunks;

/**
 * The socket of a connection that switched protocols: the bytes the HTTP parser had already read come first, then the
 * socket's own.
 *
 * @internal
 *
 * @implements \IteratorAggregate<int, string>
 */
final class UpgradedSocket implements Socket, \IteratorAggregate
{
    use ReadsInChunks;

    public function __construct(private readonly Socket $socket, private string $early) {}

    public function read(?\Amp\Cancellation $cancellation = null, ?int $limit = null): ?string
    {
        if ($this->early === '') {
            return $this->socket->read($cancellation, $limit);
        }
        $take = $limit === null ? strlen($this->early) : min($limit, strlen($this->early));
        $chunk = substr($this->early, 0, $take);
        $this->early = substr($this->early, $take);

        return $chunk;
    }

    public function isReadable(): bool
    {
        return $this->early !== '' || $this->socket->isReadable();
    }

    public function write(string $bytes): void
    {
        $this->socket->write($bytes);
    }

    public function end(): void
    {
        $this->socket->end();
    }

    public function isWritable(): bool
    {
        return $this->socket->isWritable();
    }

    public function close(): void
    {
        $this->early = '';
        $this->socket->close();
    }

    public function isClosed(): bool
    {
        return $this->socket->isClosed();
    }

    public function onClose(Closure $onClose): void
    {
        $this->socket->onClose($onClose);
    }

    public function getLocalAddress(): SocketAddress
    {
        return $this->socket->getLocalAddress();
    }

    public function getRemoteAddress(): SocketAddress
    {
        return $this->socket->getRemoteAddress();
    }

    public function setupTls(?Cancellation $cancellation = null): void
    {
        $this->socket->setupTls($cancellation);
    }

    public function getTlsInfo(): ?TlsInfo
    {
        return $this->socket->getTlsInfo();
    }

    public function unreference(): void
    {
        $this->socket->unreference();
    }

    public function reference(): void
    {
        $this->socket->reference();
    }
}
