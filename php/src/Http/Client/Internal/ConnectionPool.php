<?php

declare(strict_types=1);

namespace Raphp\Http\Client\Internal;

use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Http\Uri;
use Raphp\Network\Network;
use Raphp\Socket\ClientTlsContext;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;

/**
 * The client's connections, by scheme, host and port: at most `$perHost` open at once to one; kept-alive ones wait
 * idle (closed after `$idleSeconds`, and never keeping the program running) for the next request; requests over the
 * limit wait their turn.
 *
 * @internal
 */
final class ConnectionPool
{
    /** @var array<string, list<Http1Connection>> */
    private array $idle = [];

    /** @var array<string, int> */
    private array $open = [];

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
    public function acquire(Uri $uri, float $connectTimeout, Cancellation $until, bool $fresh = false): Http1Connection
    {
        $https = $uri->getScheme() === 'https';
        $port = $uri->getPort() ?? ($https ? 443 : 80);
        $key = "{$uri->getScheme()}://{$uri->getHost()}:{$port}";
        while (true) {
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
            if (($this->open[$key] ?? 0) < $this->perHost) {
                $this->open[$key] = ($this->open[$key] ?? 0) + 1;
                try {
                    $socket = $this->network->connect("tcp://{$uri->getHost()}:{$port}", $connectTimeout, $until, $https ? $this->tls : null);
                } catch (\Throwable $error) {
                    $this->lost($key);

                    throw $error;
                }
                $connection = new Http1Connection($key, $socket, $this);
                $socket->onClose(fn() => $this->closed($connection));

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
