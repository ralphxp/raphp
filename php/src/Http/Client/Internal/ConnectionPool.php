<?php

declare(strict_types=1);

namespace Raphp\Http\Client\Internal;

use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Http\ClientLimits;
use Raphp\Http\Uri;
use Raphp\Network\Network;
use Raphp\Socket\ClientTlsContext;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;

/**
 * The client's connections, by scheme, host and port: at most `$perHost` open at once to one; kept-alive ones wait
 * idle (closed after `$idleSeconds`, and never keeping the program running) for the next request; requests over the
 * limit wait their turn. An HTTP/2 connection (agreed by ALPN) is shared: requests go on it while the server allows
 * more streams at once.
 *
 * @internal
 */
final class ConnectionPool
{
    /** @var array<string, list<Http1Connection>> */
    private array $idle = [];

    /** @var array<string, list<Http2Connection>> */
    private array $shared = [];

    /** @var array<string, int> */
    private array $open = [];

    /** @var array<string, string> the protocol the last connection to each HTTPS origin agreed */
    private array $protocols = [];

    /** @var array<string, true> HTTPS origins with a connection being made that may turn out HTTP/2 */
    private array $probing = [];

    /** @var array<string, list<Suspension<null>>> */
    private array $waiting = [];

    public function __construct(
        private readonly int $perHost,
        private readonly Network $network,
        private readonly ClientTlsContext $tls,
        private readonly float $idleSeconds = 15.0,
    ) {}

    /**
     * A connection for the URL: an idle one (unless `$fresh`), a new one, or the first freed.
     *
     * @throws \Raphp\Network\NetworkException when a new connection cannot be made
     * @throws CancelledException
     */
    public function acquire(Uri $uri, ClientLimits $limits, Cancellation $until, bool $fresh = false): Http1Connection|Http2Connection
    {
        $https = $uri->getScheme() === 'https';
        $port = $uri->getPort() ?? ($https ? 443 : 80);
        $key = "{$uri->getScheme()}://{$uri->getHost()}:{$port}";
        while (true) {
            foreach ($fresh ? [] : $this->shared[$key] ?? [] as $shared) {
                if ($shared->hasRoom()) {
                    $shared->reused = true;

                    return $shared;
                }
            }
            while (!$fresh && isset($this->idle[$key]) && ($connection = array_pop($this->idle[$key])) !== null) {
                if ($this->idle[$key] === []) {
                    unset($this->idle[$key]);
                }
                if ($connection->idleTimer !== null) {
                    EventLoop::cancel($connection->idleTimer);
                    $connection->idleTimer = null;
                }
                if (!$connection->isClosed()) {
                    $connection->reused = true;

                    return $connection;
                }
            }
            // Until a connection says whether the origin speaks HTTP/2, the others wait for it rather than each
            // making a connection that one would have carried.
            // Nor while an HTTP/2 connection has not yet said how many requests it takes at once.
            $mayShare = $https && !isset($this->shared[$key]) && ($this->protocols[$key] ?? 'h2') === 'h2';
            $settling = array_filter($this->shared[$key] ?? [], static fn(Http2Connection $shared): bool => !$shared->isSettled()) !== [];
            if (($this->open[$key] ?? 0) < $this->perHost && !($mayShare && isset($this->probing[$key])) && !$settling) {
                $this->open[$key] = ($this->open[$key] ?? 0) + 1;
                if ($mayShare) {
                    $this->probing[$key] = true;
                }
                try {
                    $socket = $this->network->connect("tcp://{$uri->getHost()}:{$port}", $limits->connectTimeout, $until, $https ? $this->tls : null);
                } catch (\Throwable $error) {
                    $this->probed($key, $mayShare);
                    $this->lost($key);

                    throw $error;
                }
                if ($https) {
                    $this->protocols[$key] = $socket->getTlsInfo()?->getApplicationLayerProtocol() ?? 'http/1.1';
                }
                if ($https && $this->protocols[$key] === 'h2') {
                    $shared = new Http2Connection($key, $socket, $this, $limits->headerBytes, $this->idleSeconds);
                    $this->shared[$key][] = $shared;
                    $socket->onClose(fn() => $this->closedShared($shared));
                    $this->probed($key, $mayShare);

                    return $shared;
                }
                $connection = new Http1Connection($key, $socket, $this);
                $socket->onClose(fn() => $this->closed($connection));
                $this->probed($key, $mayShare);

                return $connection;
            }
            /** @var Suspension<null> $suspension */
            $suspension = EventLoop::getSuspension();
            $this->waiting[$key][] = $suspension;
            $id = $until->subscribe(function (CancelledException $cancelled) use ($key, $suspension): void {
                $this->waiting[$key] = array_values(array_filter($this->waiting[$key] ?? [], static fn(Suspension $waiting): bool => $waiting !== $suspension));
                $suspension->throw($cancelled);
            });
            try {
                $suspension->suspend();
            } finally {
                $until->unsubscribe($id);
            }
        }
    }

    /** A connection whose exchange is over and that may be kept. */
    public function release(Http1Connection $connection): void
    {
        $connection->reused = false;
        $connection->idleTimer = EventLoop::unreference(EventLoop::delay($this->idleSeconds, $connection->close(...)));
        $this->idle[$connection->key][] = $connection;
        $this->wake($connection->key);
    }

    /** A stream of an HTTP/2 connection ended, or the server allows more: a waiting request may go on it. */
    public function streamEnded(Http2Connection $connection): void
    {
        if ($connection->hasRoom()) {
            $this->wakeAll($connection->key); // each looks again; those that find no room wait again
        }
    }

    private function closedShared(Http2Connection $connection): void
    {
        $key = $connection->key;
        $this->shared[$key] = array_values(array_filter($this->shared[$key] ?? [], static fn(Http2Connection $shared): bool => $shared !== $connection));
        if ($this->shared[$key] === []) {
            unset($this->shared[$key]);
        }
        $this->lost($key);
    }

    private function closed(Http1Connection $connection): void
    {
        if ($connection->idleTimer !== null) {
            EventLoop::cancel($connection->idleTimer);
            $connection->idleTimer = null;
        }
        $key = $connection->key;
        if (isset($this->idle[$key])) {
            $this->idle[$key] = array_values(array_filter($this->idle[$key], static fn(Http1Connection $idle): bool => $idle !== $connection));
            if ($this->idle[$key] === []) {
                unset($this->idle[$key]);
            }
        }
        $this->lost($key);
    }

    private function lost(string $key): void
    {
        $this->open[$key] = max(0, ($this->open[$key] ?? 1) - 1);
        if ($this->open[$key] === 0) {
            unset($this->open[$key]);
        }
        $this->wake($key);
    }

    /** The connection that was to tell the protocol is made, or failed: those waiting for it look again. */
    private function probed(string $key, bool $probing): void
    {
        if ($probing) {
            unset($this->probing[$key]);
            $this->wakeAll($key);
        }
    }

    private function wakeAll(string $key): void
    {
        $waiting = $this->waiting[$key] ?? [];
        unset($this->waiting[$key]);
        foreach ($waiting as $suspension) {
            $suspension->resume(null);
        }
    }

    private function wake(string $key): void
    {
        if (!isset($this->waiting[$key])) {
            return;
        }
        $next = array_shift($this->waiting[$key]);
        if ($this->waiting[$key] === []) {
            unset($this->waiting[$key]);
        }
        $next?->resume(null);
    }
}
