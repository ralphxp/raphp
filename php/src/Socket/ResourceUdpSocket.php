<?php

declare(strict_types=1);

namespace Raphp\Socket;

use Closure;
use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Async\CompositeCancellation;
use Raphp\Async\DeferredCancellation;
use Raphp\Async\DeferredFuture;
use Raphp\Socket\Internal\Addresses;
use Raphp\Socket\Internal\Wait;

/** A UDP socket over a PHP stream resource. */
final class ResourceUdpSocket implements UdpSocket
{
    /** The largest datagram over IPv4. */
    private const int MAX = 65_507;

    /** @var resource|null */
    private $resource;

    private bool $receiving = false;

    private readonly SocketAddress $address;

    /** @var DeferredFuture<null> */
    private readonly DeferredFuture $closed;

    /** Ends a receive() that waits when the socket is closed. */
    private readonly DeferredCancellation $closing;

    /** @param resource $resource a bound UDP stream socket */
    public function __construct($resource)
    {
        stream_set_blocking($resource, false);
        $this->resource = $resource;
        $this->address = Addresses::of($resource, false);
        $this->closed = new DeferredFuture();
        $this->closing = new DeferredCancellation();
    }

    public function receive(?Cancellation $cancellation = null): ?array
    {
        if ($this->receiving) {
            throw new PendingAcceptError('receive()');
        }
        $this->receiving = true;
        try {
            while (is_resource($this->resource)) {
                $from = '';
                $data = @stream_socket_recvfrom($this->resource, self::MAX, 0, $from);
                if (is_string($data) && is_string($from) && $from !== '') {
                    return [InternetAddress::fromString($from), $data];
                }
                $closing = $this->closing->getCancellation();
                try {
                    Wait::readable($this->resource, $cancellation === null ? $closing : new CompositeCancellation($cancellation, $closing));
                } catch (CancelledException $exception) {
                    if ($closing->isRequested()) {
                        return null;
                    }

                    throw $exception;
                }
            }

            return null;
        } finally {
            $this->receiving = false;
        }
    }

    public function send(SocketAddress $address, string $data): void
    {
        if (!is_resource($this->resource)) {
            throw new SocketException('the UDP socket is closed');
        }
        $error = null;
        set_error_handler(static function (int $code, string $message) use (&$error): bool {
            $error = $message;

            return true;
        });
        try {
            $sent = stream_socket_sendto($this->resource, $data, 0, $address->toString());
        } finally {
            restore_error_handler();
        }
        if ($sent !== strlen($data)) {
            throw new SocketException("cannot send a datagram of " . strlen($data) . " bytes to {$address}" . ($error === null ? '' : ": {$error}"));
        }
    }

    public function getAddress(): SocketAddress
    {
        return $this->address;
    }

    public function close(): void
    {
        $this->closing->cancel();
        if (is_resource($this->resource)) {
            fclose($this->resource);
        }
        $this->resource = null;
        if (!$this->closed->isComplete()) {
            $this->closed->complete();
        }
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
}
