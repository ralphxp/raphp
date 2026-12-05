<?php

declare(strict_types=1);

namespace Raphp\Stream\Internal;

use Raphp\Async\DeferredFuture;
use Raphp\Stream\ClosedException;
use Raphp\Stream\StreamException;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;

/**
 * What a writable resource stream shares with its event-loop watcher: the bytes still to write, each with the writer
 * waiting for them (null for the first parts of a large write). The watcher holds this, not the stream.
 *
 * @internal
 */
final class WriteState
{
    /** @var resource|null */
    public $resource;

    public bool $writable = true;

    /** @var \SplQueue<array{string, ?Suspension<null>}> */
    public readonly \SplQueue $queue;

    /** @var DeferredFuture<null> */
    public readonly DeferredFuture $closed;

    /** The most a write hands over in one call where writes are sliced ({@see self::writeSliced()}). */
    public const int SLICE = 65_536;

    /** Whether writes are sliced: on Windows (F132). Tests turn it on elsewhere to run the same code. */
    public static bool $sliced = PHP_OS_FAMILY === 'Windows';

    /** The last write's warning, kept by one shared handler (a closure made per write cost a little on every request). */
    private static ?string $error = null;

    /** @var ?\Closure(int, string): bool */
    private static ?\Closure $record = null;

    /** @param resource $resource */
    public function __construct($resource)
    {
        $this->resource = $resource;
        $this->queue = new \SplQueue();
        $this->closed = new DeferredFuture();
    }

    /**
     * Writes what the resource takes now; returns the bytes written, or a failure when the resource is gone or
     * refused even one byte with an error.
     */
    public function writeNow(string $bytes): int|StreamException
    {
        if (!is_resource($this->resource)) {
            return new ClosedException('the stream was closed by the other side');
        }
        self::$error = null;
        set_error_handler(self::$record ??= static function (int $code, string $message): bool {
            self::$error = $message;

            return true;
        });
        try {
            $written = self::$sliced && strlen($bytes) > self::SLICE ? $this->writeSliced($bytes) : fwrite($this->resource, $bytes);
        } finally {
            restore_error_handler();
        }
        $error = self::lastError();
        $written = (int) $written;
        if ($written === 0 && ($error !== null || feof($this->resource))) {
            return new StreamException($error === null ? 'the other side closed the stream' : "writing failed: {$error}");
        }

        return $written;
    }

    /**
     * Hands the bytes over a slice at a time, stopping at the first slice not taken whole. Windows takes a whole
     * non-blocking write of any size whenever the socket's buffer is not full when it is made (measured: 16 MiB writes
     * were taken whole with a 64 KiB buffer and nobody reading), so a write in one piece would never wait for the
     * reader. A slice at a time, it holds at most about a slice beyond the buffer (F132).
     *
     * @return int|false the bytes taken; false when the first slice failed
     */
    private function writeSliced(string $bytes): int|false
    {
        \assert(is_resource($this->resource));
        $written = 0;
        $length = strlen($bytes);
        do {
            $taken = fwrite($this->resource, substr($bytes, $written, self::SLICE));
            if ($taken === false) {
                return $written === 0 ? false : $written;
            }
            $written += $taken;
        } while ($taken === self::SLICE && $written < $length);

        return $written;
    }

    /** The warning the last write left (read through a call: the handler sets it behind the analyser's back). */
    private static function lastError(): ?string
    {
        return self::$error;
    }

    /** Writes queued bytes until the resource takes no more; called by the watcher. */
    public function flush(string $watcher): void
    {
        while (!$this->queue->isEmpty()) {
            [$bytes, $writer] = $this->queue->dequeue();
            $written = $this->writeNow($bytes);
            if ($written instanceof StreamException) {
                EventLoop::cancel($watcher); // the resource is closed next: no select may see it again (F122)
                $this->fail($written, $writer);

                return;
            }
            if ($written < strlen($bytes)) {
                $this->queue->unshift([substr($bytes, $written), $writer]);

                return;
            }
            $writer?->resume(null);
        }
        if ($this->writable) {
            EventLoop::disable($watcher);
        } else {
            $this->finish($watcher); // end() was called: everything is written now
        }
    }

    /** A write failed: it and every write after it fail, and nothing more can be written. */
    /** @param ?Suspension<null> $writer */
    public function fail(StreamException $exception, ?Suspension $writer = null): void
    {
        $this->writable = false;
        $writer?->throw($exception);
        while (!$this->queue->isEmpty()) {
            $this->queue->dequeue()[1]?->throw($exception);
        }
        $this->shutdown();
        if (!$this->closed->isComplete()) {
            $this->closed->complete();
        }
    }

    /** No more writing: a socket's writing side is shut, another stream closed; the close callbacks run. */
    public function finish(?string $watcher = null): void
    {
        if ($watcher !== null) {
            EventLoop::cancel($watcher);
        }
        $this->writable = false;
        $this->shutdown();
        if (!$this->closed->isComplete()) {
            $this->closed->complete();
        }
    }

    private function shutdown(): void
    {
        $resource = $this->resource;
        $this->resource = null;
        if (!is_resource($resource)) {
            return;
        }
        set_error_handler(static fn(): bool => true);
        try {
            if (str_contains(stream_get_meta_data($resource)['mode'], '+')) {
                stream_socket_shutdown($resource, STREAM_SHUT_WR);
            } else {
                fclose($resource);
            }
        } finally {
            restore_error_handler();
        }
    }
}
