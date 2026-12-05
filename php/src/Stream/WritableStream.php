<?php

declare(strict_types=1);

namespace Raphp\Stream;

/**
 * Where bytes are written: `write()` returns once the bytes are handed on (it waits while the other side is slow),
 * `end()` writes nothing more and closes.
 */
interface WritableStream
{
    /**
     * @throws ClosedException when the stream is closed or ended
     * @throws StreamException when writing fails
     */
    public function write(string $bytes): void;

    /** Writes nothing more: the stream closes once what is queued is written. */
    public function end(): void;

    public function isWritable(): bool;

    /** Closes at once; writes still waiting fail. */
    public function close(): void;

    public function isClosed(): bool;

    /** @param \Closure(): void $onClose run once the stream closes, at once if it is closed already */
    public function onClose(\Closure $onClose): void;
}
