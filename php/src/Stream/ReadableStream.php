<?php

declare(strict_types=1);

namespace Raphp\Stream;

use Raphp\Async\Cancellation;

/**
 * Bytes that arrive in chunks: `read()` waits for the next chunk and returns null at the end. Iterating a stream
 * gives its chunks.
 *
 * @extends \Traversable<int, string>
 */
interface ReadableStream extends \Traversable
{
    /**
     * The next chunk, waiting for it if need be; null at the end.
     *
     * @throws StreamException when the stream fails
     * @throws \Raphp\Async\CancelledException when `$cancellation` comes first
     */
    public function read(?Cancellation $cancellation = null): ?string;

    /** Whether more may come: false once the end was read, or the stream closed. */
    public function isReadable(): bool;

    /** Closes the stream; a read waiting fails. */
    public function close(): void;

    public function isClosed(): bool;

    /** @param \Closure(): void $onClose run once the stream closes, at once if it is closed already */
    public function onClose(\Closure $onClose): void;
}
