<?php

declare(strict_types=1);

namespace Raphp\Http\Server;

use Closure;
use Raphp\Async\Cancellation;

use function Raphp\Stream\buffer;

use Raphp\Stream\ReadableBuffer;
use Raphp\Stream\ReadableStream;
use Raphp\Stream\ReadsInChunks;

/**
 * The body of a request, read as it arrives. The server stops it at the size limit (a {@see ClientException} from
 * `read()`); `increaseSizeLimit()` raises the limit for this request, for a handler that expects a large upload.
 *
 * @implements \IteratorAggregate<int, string>
 */
final class RequestBody implements ReadableStream, \IteratorAggregate
{
    use ReadsInChunks;

    private readonly \Amp\ByteStream\ReadableStream $stream;

    /** @param ?Closure(int): void $upgradeSize raises the limit (given by the server) */
    public function __construct(\Amp\ByteStream\ReadableStream|string $stream = '', private readonly ?Closure $upgradeSize = null)
    {
        $this->stream = is_string($stream) ? new ReadableBuffer($stream) : $stream;
    }

    public function read(?\Amp\Cancellation $cancellation = null): ?string
    {
        return $this->stream->read($cancellation);
    }

    /**
     * Reads the whole body.
     *
     * @throws \Raphp\Stream\BufferException when it is longer than `$limit`
     * @throws ClientException when it is longer than the server's limit, or the client went away
     */
    public function buffer(?Cancellation $cancellation = null, int $limit = PHP_INT_MAX): string
    {
        return buffer($this->stream, $cancellation, $limit);
    }

    public function isReadable(): bool
    {
        return $this->stream->isReadable();
    }

    public function close(): void
    {
        $this->stream->close();
    }

    public function isClosed(): bool
    {
        return $this->stream->isClosed();
    }

    public function onClose(Closure $onClose): void
    {
        $this->stream->onClose($onClose);
    }

    /** Raises the size limit of this request's body to at least `$size` bytes. */
    public function increaseSizeLimit(int $size): void
    {
        if ($size < 0) {
            throw new \InvalidArgumentException("a size limit is not negative, not {$size}");
        }
        if ($this->upgradeSize !== null) {
            ($this->upgradeSize)($size);
        }
    }
}
