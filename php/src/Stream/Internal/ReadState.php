<?php

declare(strict_types=1);

namespace Raphp\Stream\Internal;

use Raphp\Async\DeferredFuture;
use Revolt\EventLoop\Suspension;

/**
 * What a readable resource stream shares with its event-loop watcher. The watcher holds this, not the stream, so a
 * stream nobody holds any more is destroyed and frees its watcher.
 *
 * @internal
 */
final class ReadState
{
    /** @var resource|null */
    public $resource;

    /** @var Suspension<?string>|null the reader waiting for a chunk */
    public ?Suspension $waiting = null;

    /** @var positive-int */
    public int $chunkSize;

    /** @var DeferredFuture<null> */
    public readonly DeferredFuture $closed;

    /** One handler for every read: a closure made per read cost a little on every request. */
    /** @var ?\Closure(): bool */
    private static ?\Closure $silence = null;

    /**
     * @param resource $resource
     * @param positive-int $chunkSize
     */
    public function __construct($resource, int $chunkSize, public readonly bool $singleRead)
    {
        $this->resource = $resource;
        $this->chunkSize = $chunkSize;
        $this->closed = new DeferredFuture();
    }

    /** Reads what is there now: a chunk, '' when nothing is, false when the resource is gone. */
    /** @param positive-int $limit */
    public function readNow(int $limit): string|false
    {
        if (!is_resource($this->resource)) {
            return false;
        }
        set_error_handler(self::$silence ??= static fn(): bool => true);
        try {
            return $this->singleRead ? fread($this->resource, $limit) : stream_get_contents($this->resource, $limit);
        } finally {
            restore_error_handler();
        }
    }

    /** The waiting reader gets this exception instead of a chunk (its read was cancelled). */
    public function stopWaiting(\Throwable $exception): void
    {
        $waiting = $this->waiting;
        $this->waiting = null;
        $waiting?->throw($exception);
    }

    /** The end: no more chunks, a waiting reader gets null, and the close callbacks run. */
    public function end(): void
    {
        $this->resource = null;
        $waiting = $this->waiting;
        $this->waiting = null;
        $waiting?->resume(null);
        if (!$this->closed->isComplete()) {
            $this->closed->complete();
        }
    }
}
