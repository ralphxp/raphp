<?php

declare(strict_types=1);

namespace Raphp\Stream;

use Closure;
use Raphp\Stream\Internal\WriteState;
use Revolt\EventLoop;

/**
 * A writable PHP stream resource (a socket, a pipe, a file) written without blocking: `write()` writes what the
 * resource takes at once and waits on the event loop for the rest. Writes are made in the order they were called.
 */
final class WritableResourceStream implements WritableStream
{
    /** A large write is queued in parts of this size, so each part is copied once. */
    private const int PART = 131_072;

    private readonly WriteState $state;

    private readonly string $watcher;

    /**
     * @param resource $resource a stream open for writing; it is made non-blocking
     *
     * @throws \InvalidArgumentException when it is not a writable stream
     */
    public function __construct(mixed $resource)
    {
        if (!is_resource($resource) || get_resource_type($resource) !== 'stream') {
            throw new \InvalidArgumentException('a writable stream needs an open stream resource');
        }
        $mode = stream_get_meta_data($resource)['mode'];
        if (str_contains($mode, 'r') && !str_contains($mode, '+')) {
            throw new \InvalidArgumentException("the stream is not open for writing (mode {$mode})");
        }
        stream_set_blocking($resource, false);
        stream_set_write_buffer($resource, 0);

        $state = $this->state = new WriteState($resource);
        $this->watcher = EventLoop::disable(EventLoop::onWritable($resource, static function (string $watcher) use ($state): void {
            $state->flush($watcher);
        }));
    }

    /**
     * Writes the bytes; returns once they are all handed to the resource.
     *
     * @throws ClosedException when the stream is closed or ended
     * @throws StreamException when writing fails (the other side went away)
     */
    public function write(string $bytes): void
    {
        $state = $this->state;
        if (!$state->writable) {
            throw new ClosedException('the stream is not writable');
        }
        if ($bytes === '') {
            return;
        }
        if ($state->queue->isEmpty()) {
            $written = $state->writeNow($bytes);
            if ($written instanceof StreamException) {
                $this->free($written);

                throw $written;
            }
            if ($written === strlen($bytes)) {
                return;
            }
            $bytes = substr($bytes, $written);
        }
        $parts = strlen($bytes) > self::PART ? str_split($bytes, self::PART) : [$bytes];
        $bytes = ''; // only the queued parts stay: a large write is not held twice while it waits
        $last = array_pop($parts);
        foreach ($parts as $part) {
            $state->queue->enqueue([$part, null]);
        }
        $writer = EventLoop::getSuspension();
        $state->queue->enqueue([$last, $writer]);
        EventLoop::enable($this->watcher);
        $writer->suspend();
    }

    /** Writes nothing more: the stream closes once what is queued is written. */
    public function end(): void
    {
        $state = $this->state;
        if (!$state->writable) {
            return;
        }
        $state->writable = false;
        if ($state->queue->isEmpty()) {
            $this->free();
        } else {
            EventLoop::enable($this->watcher); // the watcher closes it when the queue is empty
        }
    }

    public function isWritable(): bool
    {
        return $this->state->writable;
    }

    /** Closes at once: writes still queued fail with a ClosedException. */
    public function close(): void
    {
        $this->free(new ClosedException('the stream was closed before the write was done'));
    }

    public function isClosed(): bool
    {
        return $this->state->resource === null;
    }

    public function onClose(Closure $onClose): void
    {
        $this->state->closed->getFuture()->finally($onClose);
    }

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
        $this->free(new ClosedException('the stream was destroyed before the write was done'));
    }

    private function free(?StreamException $pending = null): void
    {
        EventLoop::cancel($this->watcher);
        if ($pending !== null && !$this->state->queue->isEmpty()) {
            $this->state->fail($pending);

            return;
        }
        $this->state->finish();
    }
}
