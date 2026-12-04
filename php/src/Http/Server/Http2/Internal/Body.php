<?php

declare(strict_types=1);

namespace Raphp\Http\Server\Http2\Internal;

use Closure;
use Raphp\Async\CancelledException;
use Raphp\Async\DeferredFuture;
use Raphp\Async\Internal\AmpBridge;
use Raphp\Stream\PendingReadError;
use Raphp\Stream\ReadableStream;
use Raphp\Stream\ReadsInChunks;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;

/**
 * The request body of an HTTP/2 stream. What arrives is kept until read; flow control bounds it (the peer may send no
 * more than the window this side gives), and each read gives the bytes back to the window (`$onRead`).
 *
 * @internal
 *
 * @implements \IteratorAggregate<int, string>
 */
final class Body implements ReadableStream, \IteratorAggregate
{
    use ReadsInChunks;

    /** @var \SplQueue<string> */
    private readonly \SplQueue $chunks;

    private bool $ended = false;

    private ?\Throwable $failure = null;

    private bool $closed = false;

    /** @var ?Suspension<null> */
    private ?Suspension $reader = null;

    /** @var DeferredFuture<null> */
    private readonly DeferredFuture $done;

    /** @param Closure(int): void $onRead given the number of bytes read, to give them back to the windows */
    public function __construct(private readonly Closure $onRead)
    {
        $this->chunks = new \SplQueue();
        $this->done = new DeferredFuture();
    }

    public function push(string $data): void
    {
        if ($this->closed) {
            ($this->onRead)(strlen($data)); // nobody reads: give the window back at once

            return;
        }
        $this->chunks->enqueue($data);
        $this->wake();
    }

    public function end(): void
    {
        $this->ended = true;
        $this->wake();
        $this->finish();
    }

    public function fail(\Throwable $failure): void
    {
        $this->failure ??= $failure;
        $reader = $this->reader;
        $this->reader = null;
        $reader?->throw($failure);
        $this->finish();
    }

    public function read(?\Amp\Cancellation $cancellation = null): ?string
    {
        if ($this->reader !== null) {
            throw new PendingReadError();
        }
        while ($this->chunks->isEmpty()) {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            if ($this->ended || $this->closed) {
                return null;
            }
            $cancellation = AmpBridge::optional($cancellation);
            $cancellation?->throwIfRequested();
            /** @var Suspension<null> $reader */
            $reader = EventLoop::getSuspension();
            $this->reader = $reader;
            $id = $cancellation?->subscribe(function (CancelledException $exception): void {
                $reader = $this->reader;
                $this->reader = null;
                $reader?->throw($exception);
            });
            try {
                $reader->suspend();
            } finally {
                $this->reader = null;
                if ($cancellation !== null && $id !== null) {
                    $cancellation->unsubscribe($id);
                }
            }
        }
        $chunk = $this->chunks->dequeue();
        ($this->onRead)(strlen($chunk));

        return $chunk;
    }

    public function isReadable(): bool
    {
        return !$this->closed && (!$this->ended || !$this->chunks->isEmpty());
    }

    public function close(): void
    {
        $this->closed = true;
        $unread = 0;
        while (!$this->chunks->isEmpty()) {
            $unread += strlen($this->chunks->dequeue());
        }
        if ($unread > 0) {
            ($this->onRead)($unread);
        }
        $this->wake();
        $this->finish();
    }

    public function isClosed(): bool
    {
        return $this->closed || ($this->ended && $this->chunks->isEmpty());
    }

    public function onClose(Closure $onClose): void
    {
        $this->done->getFuture()->finally($onClose);
    }

    private function wake(): void
    {
        $reader = $this->reader;
        $this->reader = null;
        $reader?->resume(null);
    }

    private function finish(): void
    {
        if (!$this->done->isComplete()) {
            $this->done->complete();
        }
    }
}
