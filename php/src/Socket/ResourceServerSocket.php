<?php

declare(strict_types=1);

namespace Raphp\Socket;

use Closure;
use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Async\DeferredFuture;
use Raphp\Socket\Internal\Addresses;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;

/** A listening socket over a PHP stream resource. */
final class ResourceServerSocket implements ServerSocket
{
    /** @var resource|null */
    private $resource;

    private readonly string $watcher;

    /** @var \ArrayObject<string, Suspension<?bool>|null> the accept() waiting, shared with the watcher */
    private readonly \ArrayObject $waiting;

    private readonly SocketAddress $address;

    /** @var DeferredFuture<null> */
    private readonly DeferredFuture $closed;

    /**
     * @param resource $resource a listening stream socket
     * @param positive-int $chunkSize for the connections it accepts
     */
    public function __construct($resource, private readonly ?ServerTlsContext $tls = null, private readonly int $chunkSize = 65_536)
    {
        stream_set_blocking($resource, false);
        $this->resource = $resource;
        $this->address = Addresses::of($resource, false);
        $this->closed = new DeferredFuture();
        /** @var \ArrayObject<string, Suspension<?bool>|null> $waiting */
        $waiting = new \ArrayObject(['accept' => null]);
        $this->waiting = $waiting;
        $this->watcher = EventLoop::disable(EventLoop::onReadable($resource, static function (string $watcher) use ($waiting): void {
            EventLoop::disable($watcher);
            $suspension = $waiting['accept'];
            $waiting['accept'] = null;
            $suspension?->resume(true);
        }));
    }

    public function accept(?Cancellation $cancellation = null): ?Socket
    {
        if ($this->waiting['accept'] !== null) {
            throw new PendingAcceptError();
        }
        while (is_resource($this->resource)) {
            $client = @stream_socket_accept($this->resource, 0);
            if ($client !== false) {
                return new ResourceSocket($client, $this->tls, $this->chunkSize);
            }
            $cancellation?->throwIfRequested();
            /** @var Suspension<?bool> $suspension */
            $suspension = EventLoop::getSuspension();
            $this->waiting['accept'] = $suspension;
            EventLoop::enable($this->watcher);
            $waiting = $this->waiting;
            $watcher = $this->watcher;
            $id = $cancellation?->subscribe(static function (CancelledException $exception) use ($waiting, $watcher): void {
                $suspension = $waiting['accept'];
                $waiting['accept'] = null;
                EventLoop::disable($watcher);
                $suspension?->throw($exception);
            });
            try {
                if ($suspension->suspend() === null) {
                    return null; // closed while waiting
                }
            } finally {
                if ($cancellation !== null && $id !== null) {
                    $cancellation->unsubscribe($id);
                }
            }
        }

        return null;
    }

    /**
     * A connection already waiting to be accepted, without waiting for one; null when there is none (or it is closed).
     * Used to empty the queue before closing (F136): with `SO_REUSEPORT` the system resets the connections still
     * queued on a listener that closes.
     *
     * @phpstan-impure
     */
    public function acceptWaiting(): ?Socket
    {
        if (!is_resource($this->resource)) {
            return null;
        }
        $client = @stream_socket_accept($this->resource, 0);

        return $client === false ? null : new ResourceSocket($client, $this->tls, $this->chunkSize);
    }

    /** @return resource|null the listening socket, to hand to other processes (P10.5); null once closed */
    public function getResource()
    {
        return $this->resource;
    }

    public function getAddress(): SocketAddress
    {
        return $this->address;
    }

    public function close(): void
    {
        if ($this->resource === null) {
            return;
        }
        EventLoop::cancel($this->watcher);
        if (is_resource($this->resource)) {
            fclose($this->resource);
        }
        $this->resource = null;
        $suspension = $this->waiting['accept'];
        $this->waiting['accept'] = null;
        $suspension?->resume(null);
        $this->closed->complete();
    }

    public function isClosed(): bool
    {
        return $this->resource === null;
    }

    /** @param Closure(): void $onClose */
    public function onClose(Closure $onClose): void
    {
        $this->closed->getFuture()->finally($onClose);
    }

    public function unreference(): void
    {
        if ($this->resource !== null) {
            EventLoop::unreference($this->watcher);
        }
    }

    public function reference(): void
    {
        if ($this->resource !== null) {
            EventLoop::reference($this->watcher);
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}
