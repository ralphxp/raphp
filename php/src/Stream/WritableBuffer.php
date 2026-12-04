<?php

declare(strict_types=1);

namespace Raphp\Stream;

use Closure;
use Raphp\Async\Cancellation;
use Raphp\Async\DeferredFuture;

/** A writable stream that keeps what is written in memory; `buffer()` gives all of it once the stream is ended. */
final class WritableBuffer implements WritableStream
{
    private string $contents = '';

    private bool $writable = true;

    /** @var DeferredFuture<string> */
    private readonly DeferredFuture $ended;

    public function __construct()
    {
        $this->ended = new DeferredFuture();
    }

    /** @throws ClosedException when the stream is ended */
    public function write(string $bytes): void
    {
        if (!$this->writable) {
            throw new ClosedException('the stream is not writable');
        }
        $this->contents .= $bytes;
    }

    public function end(): void
    {
        $this->close();
    }

    public function isWritable(): bool
    {
        return $this->writable;
    }

    /** Everything written, once the stream is ended or closed (it waits until then). */
    public function buffer(?Cancellation $cancellation = null): string
    {
        return $this->ended->getFuture()->await($cancellation);
    }

    public function close(): void
    {
        $this->writable = false;
        if (!$this->ended->isComplete()) {
            $this->ended->complete($this->contents);
        }
    }

    public function isClosed(): bool
    {
        return !$this->writable;
    }

    public function onClose(Closure $onClose): void
    {
        $this->ended->getFuture()->finally($onClose);
    }
}
