<?php

declare(strict_types=1);

namespace Raphp\Stream;

use Closure;
use Raphp\Async\Cancellation;
use Raphp\Async\DeferredFuture;

/**
 * A string as a readable stream: one chunk, then the end (none if the string is empty).
 *
 * @implements \IteratorAggregate<int, string>
 */
final class ReadableBuffer implements ReadableStream, \IteratorAggregate
{
    use ReadsInChunks;

    private ?string $contents;

    /** @var DeferredFuture<null> */
    private readonly DeferredFuture $closed;

    public function __construct(string $contents = '')
    {
        $this->contents = $contents === '' ? null : $contents;
        $this->closed = new DeferredFuture();
        if ($this->contents === null) {
            $this->closed->complete();
        }
    }

    public function read(?Cancellation $cancellation = null): ?string
    {
        $contents = $this->contents;
        $this->close();

        return $contents;
    }

    public function isReadable(): bool
    {
        return $this->contents !== null;
    }

    public function close(): void
    {
        $this->contents = null;
        if (!$this->closed->isComplete()) {
            $this->closed->complete();
        }
    }

    public function isClosed(): bool
    {
        return $this->contents === null;
    }

    public function onClose(Closure $onClose): void
    {
        $this->closed->getFuture()->finally($onClose);
    }
}
