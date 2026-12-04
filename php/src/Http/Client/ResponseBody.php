<?php

declare(strict_types=1);

namespace Raphp\Http\Client;

use Closure;
use Raphp\Async\Cancellation;
use Raphp\Async\Internal\AmpBridge;

use function Raphp\Stream\buffer;

use Raphp\Stream\ReadableStream;
use Raphp\Stream\ReadsInChunks;
use Raphp\Stream\StreamException;

/**
 * A response's body, read as it arrives. Reading fails with a {@see StreamException} when the body is over the client's
 * `responseBytes` (its previous a {@see ParseException}) or a timeout passes (its previous a {@see TimeoutException}).
 * Its connection goes back to the pool when the body has been read to its end; a body closed or dropped before that
 * closes its connection.
 *
 * @implements \IteratorAggregate<int, string>
 */
final class ResponseBody implements ReadableStream, \IteratorAggregate
{
    use ReadsInChunks;

    private bool $ended = false;

    private bool $closed = false;

    /** @var list<Closure(): void> */
    private array $onClose = [];

    /**
     * @internal made by the client
     *
     * @param Closure(?Cancellation): ?string $next the next piece, null at the end
     * @param Closure(): void $abandon closes the connection when the body is not read to its end
     */
    public function __construct(private ?Closure $next, private ?Closure $abandon) {}

    public function read(?\Amp\Cancellation $cancellation = null): ?string
    {
        if ($this->closed || $this->ended || $this->next === null) {
            return null;
        }
        try {
            $piece = ($this->next)(AmpBridge::optional($cancellation));
        } catch (\Throwable $error) {
            $this->close();

            throw $error;
        }
        if ($piece === null) {
            $this->ended = true;
            $this->abandon = null;
            $this->close();
        }

        return $piece;
    }

    /**
     * Reads the whole body.
     *
     * @throws \Raphp\Stream\BufferException when it is longer than `$limit`
     * @throws StreamException when it is over the client's limit, a timeout passes, or the connection fails
     */
    public function buffer(?Cancellation $cancellation = null, int $limit = PHP_INT_MAX): string
    {
        return buffer($this, $cancellation, $limit);
    }

    public function isReadable(): bool
    {
        return !$this->closed && !$this->ended;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $abandon = $this->abandon;
        $this->abandon = null;
        $this->next = null;
        if ($abandon !== null) {
            $abandon();
        }
        foreach ($this->onClose as $callback) {
            $callback();
        }
        $this->onClose = [];
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function onClose(Closure $onClose): void
    {
        if ($this->closed) {
            $onClose();

            return;
        }
        $this->onClose[] = $onClose;
    }

    public function __destruct()
    {
        $this->close();
    }
}
