<?php

declare(strict_types=1);

namespace Raphp\Stream;

use Closure;

use function Raphp\Async\async;

use Raphp\Async\CancelledException;
use Raphp\Async\DeferredFuture;
use Raphp\Async\Future;
use Raphp\Async\Internal\AmpBridge;

/**
 * Chunks from an array or a generator as a readable stream. A generator may wait (for a timer, another stream) between
 * its chunks; it runs in its own fiber, so a cancelled `read()` returns at once and the next `read()` gets the chunk it
 * was waiting for. A value that is not a string fails the stream.
 *
 * @implements \IteratorAggregate<int, string>
 */
final class ReadableIterableStream implements ReadableStream, \IteratorAggregate
{
    use ReadsInChunks;

    /** @var \Iterator<mixed, mixed>|null */
    private ?\Iterator $chunks;

    private bool $started = false;

    /** @var Future<?string>|null the next chunk, still being made when a read was cancelled */
    private ?Future $next = null;

    private bool $reading = false;

    private ?\Throwable $failure = null;

    /** @var DeferredFuture<null> */
    private readonly DeferredFuture $closed;

    /** @param iterable<mixed, mixed> $chunks strings */
    public function __construct(iterable $chunks)
    {
        $this->chunks = is_array($chunks) ? new \ArrayIterator($chunks) : ($chunks instanceof \Iterator ? $chunks : new \IteratorIterator($chunks));
        $this->closed = new DeferredFuture();
    }

    /**
     * @throws PendingReadError when another read is waiting
     * @throws StreamException when a chunk is not a string
     * @throws CancelledException when the cancellation is requested while it waits
     */
    public function read(?\Amp\Cancellation $cancellation = null): ?string
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        if ($this->reading) {
            throw new PendingReadError();
        }
        if ($this->chunks === null) {
            return null;
        }
        $this->reading = true;
        $next = $this->next ??= async($this->advance(...));
        try {
            $chunk = $next->await(AmpBridge::optional($cancellation));
            $this->next = null;
            if ($chunk === null) {
                $this->close();
            }

            return $chunk;
        } catch (CancelledException $exception) {
            if (!$next->isComplete()) {
                throw $exception; // the read was cancelled, the stream goes on
            }

            throw $this->fail($exception);
        } catch (\Throwable $exception) {
            throw $this->fail($exception);
        } finally {
            $this->reading = false;
        }
    }

    public function isReadable(): bool
    {
        return $this->chunks !== null && $this->failure === null;
    }

    public function close(): void
    {
        $this->chunks = null;
        if (!$this->closed->isComplete()) {
            $this->closed->complete();
        }
    }

    public function isClosed(): bool
    {
        return $this->chunks === null;
    }

    public function onClose(Closure $onClose): void
    {
        $this->closed->getFuture()->finally($onClose);
    }

    private function advance(): ?string
    {
        $chunks = $this->chunks;
        if ($chunks === null) {
            return null;
        }
        if ($this->started) {
            $chunks->next();
        } else {
            $this->started = true;
            $chunks->rewind();
        }
        if (!$chunks->valid()) {
            return null;
        }
        $chunk = $chunks->current();
        if (!is_string($chunk)) {
            throw new StreamException('a chunk of a stream is a string, not ' . get_debug_type($chunk));
        }

        return $chunk;
    }

    private function fail(\Throwable $exception): \Throwable
    {
        $this->next = null;
        $this->failure = $exception;
        $this->close();

        return $exception;
    }
}
