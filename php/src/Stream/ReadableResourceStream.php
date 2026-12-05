<?php

declare(strict_types=1);

namespace Raphp\Stream;

use Closure;
use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Stream\Internal\ReadState;
use Revolt\EventLoop;

/**
 * A readable PHP stream resource (a socket, a pipe, a file) read without blocking: `read()` gives what has arrived,
 * or waits on the event loop for it. A reader that gets chunks without ever waiting lets other work run every few
 * reads, so a fast source cannot starve the loop.
 *
 * @implements \IteratorAggregate<int, string>
 */
final class ReadableResourceStream implements ReadableStream, \IteratorAggregate
{
    use ReadsInChunks;

    public const int DEFAULT_CHUNK_SIZE = 8192;

    /** Reads in a row without waiting, after which the reader lets other work run. */
    private const int BURST = 10;

    private readonly ReadState $state;

    private readonly string $watcher;

    private int $burst = 0;

    /**
     * @param resource $resource a stream open for reading; it is made non-blocking
     *
     * @throws \InvalidArgumentException when it is not a readable stream, or the chunk size is not positive
     */
    /** @var positive-int */
    private readonly int $chunkSize;

    /**
     * Windows: a pipe is read only once the event loop says it is readable. PHP's read of an empty pipe there does
     * not return at once even in non-blocking mode: it polls the pipe for up to about 32 s (F124, plan P10.13).
     */
    private readonly bool $readOnlyWhenReadable;

    public function __construct(mixed $resource, int $chunkSize = self::DEFAULT_CHUNK_SIZE)
    {
        if (!is_resource($resource) || get_resource_type($resource) !== 'stream') {
            throw new \InvalidArgumentException('a readable stream needs an open stream resource');
        }
        $meta = stream_get_meta_data($resource);
        if (!str_contains($meta['mode'], 'r') && !str_contains($meta['mode'], '+')) {
            throw new \InvalidArgumentException("the stream is not open for reading (mode {$meta['mode']})");
        }
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('the chunk size must be positive');
        }
        $this->chunkSize = $chunkSize;
        $this->readOnlyWhenReadable = PHP_OS_FAMILY === 'Windows' && $meta['stream_type'] === 'STDIO';
        stream_set_blocking($resource, false);
        stream_set_read_buffer($resource, 0);

        $state = $this->state = new ReadState($resource, $chunkSize, in_array($meta['stream_type'], ['udp_socket', 'STDIO'], true));
        $this->watcher = EventLoop::disable(EventLoop::onReadable($resource, static function (string $watcher) use ($state): void {
            $data = $state->readNow($state->chunkSize);
            if ($data === false || ($data === '' && (!is_resource($state->resource) || feof($state->resource)))) {
                EventLoop::cancel($watcher);
                $state->end();

                return;
            }
            if ($data === '') {
                return; // woken with nothing to read: keep waiting
            }
            EventLoop::disable($watcher);
            $waiting = $state->waiting;
            $state->waiting = null;
            $waiting?->resume($data);
        }));
    }

    /**
     * The next chunk, at most `$limit` bytes (the chunk size by default); null at the end.
     *
     * @throws PendingReadError when another read is waiting
     * @throws CancelledException when the cancellation is requested while it waits
     */
    public function read(?Cancellation $cancellation = null, ?int $limit = null): ?string
    {
        $limit ??= $this->chunkSize;
        if ($limit < 1) {
            throw new \InvalidArgumentException("the read limit must be positive, not {$limit}");
        }
        $state = $this->state;
        if ($state->waiting !== null) {
            throw new PendingReadError();
        }
        if ($state->resource === null) {
            return null;
        }
        if (!$this->readOnlyWhenReadable) {
            $data = $state->readNow($limit);
            if ($data === false || ($data === '' && feof($state->resource))) {
                $this->free();

                return null;
            }
            if ($data !== '') {
                $this->breathe();

                return $data;
            }
        }

        $state->chunkSize = $limit;
        $cancellation?->throwIfRequested();
        /** @var \Revolt\EventLoop\Suspension<?string> $waiting */
        $waiting = EventLoop::getSuspension();
        $state->waiting = $waiting;
        EventLoop::enable($this->watcher);
        $watcher = $this->watcher;
        $id = $cancellation?->subscribe(static function (CancelledException $exception) use ($state, $watcher): void {
            if ($state->resource !== null) {
                EventLoop::disable($watcher);
            }
            $state->stopWaiting($exception);
        });
        try {
            return $waiting->suspend();
        } finally {
            $state->chunkSize = $this->chunkSize;
            if ($cancellation !== null && $id !== null) {
                $cancellation->unsubscribe($id);
            }
        }
    }

    public function isReadable(): bool
    {
        return $this->state->resource !== null;
    }

    /** Stops reading: a socket stops receiving (its writing side stays), another stream is closed. */
    public function close(): void
    {
        $resource = $this->state->resource;
        if (is_resource($resource)) {
            set_error_handler(static fn(): bool => true);
            try {
                if (str_contains(stream_get_meta_data($resource)['mode'], '+')) {
                    stream_socket_shutdown($resource, STREAM_SHUT_RD);
                } else {
                    fclose($resource);
                }
            } finally {
                restore_error_handler();
            }
        }
        $this->free();
    }

    public function isClosed(): bool
    {
        return $this->state->resource === null;
    }

    public function onClose(Closure $onClose): void
    {
        $this->state->closed->getFuture()->finally($onClose);
    }

    /** Lets the event loop end while this stream still waits (a stream that should not keep the process alive). */
    public function unreference(): void
    {
        if ($this->state->resource !== null) {
            EventLoop::unreference($this->watcher);
        }
    }

    public function reference(): void
    {
        if ($this->state->resource !== null) {
            EventLoop::reference($this->watcher);
        }
    }

    public function __destruct()
    {
        $this->free();
    }

    /**
     * Counts the reads that did not wait since the event loop last ran other work; past a few, lets it run once, so a
     * source that always has bytes cannot starve the rest.
     */
    private function breathe(): void
    {
        if ($this->burst++ === 0) {
            EventLoop::defer(function (): void {
                $this->burst = 0;
            });
        } elseif ($this->burst > self::BURST) {
            $suspension = EventLoop::getSuspension();
            EventLoop::defer(static fn() => $suspension->resume());
            $suspension->suspend();
        }
    }

    private function free(): void
    {
        if ($this->state->resource === null && $this->state->closed->isComplete()) {
            return;
        }
        EventLoop::cancel($this->watcher);
        $this->state->end();
    }
}
