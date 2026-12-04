<?php

declare(strict_types=1);

namespace Raphp\Http\Server\Internal;

use Closure;
use Raphp\Async\CancelledException;
use Raphp\Async\DeferredFuture;
use Raphp\Async\Internal\AmpBridge;
use Raphp\Http\Server\Client;
use Raphp\Http\Server\ClientException;
use Raphp\Stream\PendingReadError;
use Raphp\Stream\ReadableStream;
use Raphp\Stream\ReadsInChunks;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;

/**
 * A request body between the connection, which pushes what arrives, and the handler, which reads it. The connection
 * waits while more than a little is unread (the client is not read faster than the handler takes it), and the body
 * fails with a 413 past its size limit.
 *
 * @internal
 *
 * @implements \IteratorAggregate<int, string>
 */
final class BodyQueue implements ReadableStream, \IteratorAggregate
{
    use ReadsInChunks;

    /** Unread bytes above which the connection waits. */
    private const int HIGH = 65_536;

    /** @var \SplQueue<string> */
    private readonly \SplQueue $chunks;

    private int $unread = 0;

    private int $received = 0;

    private bool $ended = false;

    private bool $closed = false;

    private ?\Throwable $failure = null;

    /** @var ?Suspension<?string> */
    private ?Suspension $reader = null;

    /** @var ?Suspension<null> */
    private ?Suspension $pusher = null;

    /** @var DeferredFuture<null> */
    private readonly DeferredFuture $done;

    /** @param ?Closure(): void $onFirstRead called once, before the first read (to send `100 Continue`) */
    public function __construct(private readonly Client $client, private int $limit, private ?Closure $onFirstRead = null)
    {
        $this->chunks = new \SplQueue();
        $this->done = new DeferredFuture();
    }

    /** Raises the limit (it never lowers it). */
    public function raiseLimit(int $limit): void
    {
        $this->limit = max($this->limit, $limit);
    }

    /**
     * Adds what arrived; waits while too much is unread. Returns false when the body is over its limit (it has failed)
     * or the handler closed it (what arrives is dropped).
     */
    public function push(string $data): bool
    {
        if ($this->closed || $this->failure !== null) {
            return false;
        }
        $this->received += strlen($data);
        if ($this->received > $this->limit) {
            $this->fail(new ClientException($this->client, "the request body is over its limit of {$this->limit} bytes", 413));

            return false;
        }
        $this->chunks->enqueue($data);
        $this->unread += strlen($data);
        $this->wakeReader();
        if ($this->unread > self::HIGH && !$this->closed) {
            /** @var Suspension<null> $pusher */
            $pusher = EventLoop::getSuspension();
            $this->pusher = $pusher;
            $pusher->suspend();
        }

        return !$this->closed && $this->failure === null;
    }

    public function end(): void
    {
        $this->ended = true;
        $this->wakeReader();
        $this->finish();
    }

    public function fail(\Throwable $failure): void
    {
        $this->failure ??= $failure;
        $reader = $this->reader;
        $this->reader = null;
        $reader?->throw($failure);
        $this->wakePusher();
        $this->finish();
    }

    /** Whether the whole body arrived. */
    public function isComplete(): bool
    {
        return $this->ended;
    }

    public function read(?\Amp\Cancellation $cancellation = null): ?string
    {
        if ($this->reader !== null) {
            throw new PendingReadError();
        }
        if ($this->onFirstRead !== null) {
            $first = $this->onFirstRead;
            $this->onFirstRead = null;
            $first();
        }
        while (true) {
            if (!$this->chunks->isEmpty()) {
                $chunk = $this->chunks->dequeue();
                $this->unread -= strlen($chunk);
                if ($this->unread <= self::HIGH) {
                    $this->wakePusher();
                }

                return $chunk;
            }
            if ($this->failure !== null) {
                throw $this->failure;
            }
            if ($this->ended || $this->closed) {
                return null;
            }
            $cancellation = AmpBridge::optional($cancellation);
            $cancellation?->throwIfRequested();
            /** @var Suspension<?string> $reader */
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
    }

    public function isReadable(): bool
    {
        return !$this->closed && ($this->failure !== null || !$this->ended || !$this->chunks->isEmpty());
    }

    /** The handler is done with the body: what is unread, and what still arrives, is dropped. */
    public function close(): void
    {
        $this->closed = true;
        while (!$this->chunks->isEmpty()) {
            $this->chunks->dequeue();
        }
        $this->unread = 0;
        $this->wakeReader();
        $this->wakePusher();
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

    private function wakeReader(): void
    {
        $reader = $this->reader;
        $this->reader = null;
        $reader?->resume(null);
    }

    private function wakePusher(): void
    {
        $pusher = $this->pusher;
        $this->pusher = null;
        $pusher?->resume(null);
    }

    private function finish(): void
    {
        if (!$this->done->isComplete()) {
            $this->done->complete();
        }
    }
}
