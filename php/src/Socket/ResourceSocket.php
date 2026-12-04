<?php

declare(strict_types=1);

namespace Raphp\Socket;

use Closure;
use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Async\CompositeCancellation;
use Raphp\Async\DeferredCancellation;
use Raphp\Socket\Internal\Addresses;
use Raphp\Socket\Internal\Wait;
use Raphp\Stream\ReadableResourceStream;
use Raphp\Stream\ReadsInChunks;
use Raphp\Stream\WritableResourceStream;

/**
 * A socket over a PHP stream resource: a readable and a writable resource stream on the same resource, and TLS through
 * PHP's stream crypto.
 *
 * @implements \IteratorAggregate<int, string>
 */
final class ResourceSocket implements Socket, \IteratorAggregate
{
    use ReadsInChunks;

    /** @var resource|null */
    private $resource;

    private readonly ReadableResourceStream $reader;

    private readonly WritableResourceStream $writer;

    private readonly SocketAddress $local;

    private readonly SocketAddress $remote;

    private ?TlsInfo $tlsInfo = null;

    /** Ends a TLS handshake in progress when the socket is closed, so its wait leaves no watcher on a closed resource. */
    private readonly DeferredCancellation $closing;

    /**
     * @param resource $resource a connected stream socket
     * @param positive-int $chunkSize
     */
    public function __construct(
        $resource,
        private readonly ClientTlsContext|ServerTlsContext|null $tls = null,
        int $chunkSize = ReadableResourceStream::DEFAULT_CHUNK_SIZE,
    ) {
        $this->resource = $resource;
        $this->local = Addresses::of($resource, false);
        $this->remote = Addresses::of($resource, true);
        $this->reader = new ReadableResourceStream($resource, $chunkSize);
        $this->writer = new WritableResourceStream($resource);
        $this->closing = new DeferredCancellation();
    }

    public function read(?\Amp\Cancellation $cancellation = null, ?int $limit = null): ?string
    {
        return $this->reader->read($cancellation, $limit);
    }

    public function isReadable(): bool
    {
        return $this->reader->isReadable();
    }

    public function write(string $bytes): void
    {
        $this->writer->write($bytes);
    }

    public function end(): void
    {
        $this->writer->end();
    }

    public function isWritable(): bool
    {
        return $this->writer->isWritable();
    }

    public function close(): void
    {
        $this->closing->cancel();
        $this->reader->close();
        $this->writer->close();
        if (is_resource($this->resource)) {
            fclose($this->resource);
        }
        $this->resource = null;
    }

    public function isClosed(): bool
    {
        return $this->resource === null || ($this->reader->isClosed() && $this->writer->isClosed());
    }

    public function onClose(Closure $onClose): void
    {
        $this->reader->onClose($onClose);
    }

    public function getLocalAddress(): SocketAddress
    {
        return $this->local;
    }

    public function getRemoteAddress(): SocketAddress
    {
        return $this->remote;
    }

    public function setupTls(?Cancellation $cancellation = null): void
    {
        if ($this->tlsInfo !== null) {
            return;
        }
        if ($this->tls === null) {
            throw new TlsException('this socket has no TLS context: connect or listen with one');
        }
        $resource = $this->resource;
        if (!is_resource($resource)) {
            throw new TlsException('the socket is closed');
        }
        foreach ($this->tls->toStreamOptions() as $option => $value) {
            stream_context_set_option($resource, 'ssl', $option, $value);
        }
        $server = $this->tls instanceof ServerTlsContext;
        $method = $this->tls->getMinimumVersion()->methods($server);
        while (true) {
            $error = null;
            set_error_handler(static function (int $code, string $message) use (&$error): bool {
                $error = $message;

                return true;
            });
            try {
                $done = stream_socket_enable_crypto($resource, true, $method);
            } finally {
                restore_error_handler();
            }
            if ($done === true) {
                $meta = stream_get_meta_data($resource);
                $this->tlsInfo = TlsInfo::fromMeta(is_array($meta['crypto'] ?? null) ? $meta['crypto'] : []);

                return;
            }
            if ($done === false || feof($resource)) {
                $reasons = [];
                while (($reason = openssl_error_string()) !== false) {
                    $reasons[] = $reason;
                }
                $why = $error ?? ($reasons === [] ? 'the other side closed the connection' : implode('; ', $reasons));

                throw new TlsException('the TLS handshake with ' . $this->remote . ' failed: ' . preg_replace('/^stream_socket_enable_crypto\(\): /', '', $why));
            }
            $closing = $this->closing->getCancellation();
            try {
                Wait::readable($resource, $cancellation === null ? $closing : new CompositeCancellation($cancellation, $closing)); // the handshake waits for the other side
            } catch (CancelledException $cancelled) {
                if ($closing->isRequested()) {
                    throw new TlsException('the socket was closed during the TLS handshake', 0, $cancelled);
                }

                throw $cancelled;
            }
        }
    }

    public function getTlsInfo(): ?TlsInfo
    {
        return $this->tlsInfo;
    }

    public function unreference(): void
    {
        $this->reader->unreference();
        $this->writer->unreference();
    }

    public function reference(): void
    {
        $this->reader->reference();
        $this->writer->reference();
    }

    /** @return resource|null */
    public function getResource()
    {
        return $this->resource;
    }
}
