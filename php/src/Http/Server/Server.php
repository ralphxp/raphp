<?php

declare(strict_types=1);

namespace Raphp\Http\Server;

use Closure;
use LogicException;
use Psr\Log\LoggerInterface;

use function Raphp\Async\async;
use function Raphp\Async\delay;

use Raphp\Http\Server\Internal\Http1Connection;
use Raphp\Http\ServerLimits;
use Raphp\Network\Network;
use Raphp\Network\SocketNetwork;
use Raphp\Socket\InternetAddress;
use Raphp\Socket\ServerSocket;
use Raphp\Socket\ServerTlsContext;
use Raphp\Socket\Socket;
use Raphp\Socket\SocketAddress;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;

/**
 * Raphp's HTTP/1.1 server (plan P10.4): listens on its addresses, plain or TLS, and answers each request with the
 * handler. Limits from {@see ServerLimits}: the size of a request's head and body, the stream and idle timeouts, the
 * connections at once (overall and per IP: the ones over are closed at once), and the requests handled at once (the
 * ones over wait their turn).
 */
final class Server
{
    /** @var list<array{string, ?ServerTlsContext}> */
    private array $exposed = [];

    /** @var list<ServerSocket> */
    private array $listeners = [];

    /** @var array<int, Http1Connection> */
    private array $connections = [];

    /** @var array<string, int> open connections per client IP */
    private array $perIp = [];

    private int $nextId = 0;

    private int $handling = 0;

    /** @var \SplQueue<Suspension<null>> requests waiting for a slot */
    private readonly \SplQueue $waiting;

    private bool $started = false;

    /**
     * @param bool $limitLoopback whether connections from this machine count against `connectionsPerIp` too (they do
     *                            not by default: a local proxy or load test makes many)
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ServerLimits $limits = new ServerLimits(),
        private readonly Network $network = new SocketNetwork(),
        private readonly bool $limitLoopback = false,
    ) {
        $this->waiting = new \SplQueue();
    }

    /** Adds an address to listen on (`tcp://host:port`, `unix:///path`), with TLS if a context is given. */
    public function expose(string $address, ?ServerTlsContext $tls = null): void
    {
        if ($this->started) {
            throw new LogicException('the server has started already');
        }
        $this->exposed[] = [$address, $tls];
    }

    /**
     * Starts listening and answering.
     *
     * @param ?Closure(int, ?string): Response $errorPage the response for an error status (a plain page by default)
     *
     * @throws \Raphp\Network\NetworkException when an address cannot be listened on (none is then)
     */
    public function start(RequestHandler $handler, ?Closure $errorPage = null): void
    {
        if ($this->started) {
            throw new LogicException('the server has started already');
        }
        if ($this->exposed === []) {
            throw new LogicException('expose an address before starting the server');
        }
        $errorPage ??= self::errorPage(...);
        $listeners = [];
        try {
            foreach ($this->exposed as [$address, $tls]) {
                $listeners[] = [$this->network->listen($address, 1024, $tls), $tls !== null];
            }
        } catch (\Throwable $error) {
            foreach ($listeners as [$listener]) {
                $listener->close();
            }

            throw $error;
        }
        $this->started = true;
        foreach ($listeners as [$listener, $tls]) {
            $this->listeners[] = $listener;
            async(fn() => $this->accept($listener, $tls, $handler, $errorPage));
        }
    }

    /** @return list<SocketAddress> the addresses listened on (with the port the system chose for `:0`) */
    public function getAddresses(): array
    {
        return array_map(static fn(ServerSocket $listener): SocketAddress => $listener->getAddress(), $this->listeners);
    }

    /**
     * Stops: no new connection; idle ones are closed at once, the requests in progress get up to `$grace` seconds to
     * be answered.
     */
    public function stop(float $grace = 3.0): void
    {
        foreach ($this->listeners as $listener) {
            $listener->close();
        }
        $this->listeners = [];
        foreach ($this->connections as $connection) {
            $connection->stop();
        }
        $deadline = hrtime(true) + (int) ($grace * 1e9);
        while (array_filter($this->connections, static fn(Http1Connection $connection): bool => $connection->isBusy()) !== [] && hrtime(true) < $deadline) {
            delay(0.01);
        }
        foreach ($this->connections as $connection) {
            $connection->stop();
        }
        $this->started = false;
    }

    /** @param Closure(int, ?string): Response $errorPage */
    private function accept(ServerSocket $listener, bool $tls, RequestHandler $handler, Closure $errorPage): void
    {
        while (($socket = $listener->accept()) !== null) {
            $remote = $socket->getRemoteAddress();
            $ip = $remote instanceof InternetAddress ? $remote->getAddress() : '';
            if (!$this->limitLoopback && ($ip === '::1' || str_starts_with($ip, '127.'))) {
                $ip = ''; // from this machine: not limited per IP
            }
            if (count($this->connections) >= $this->limits->connections || ($ip !== '' && ($this->perIp[$ip] ?? 0) >= $this->limits->connectionsPerIp)) {
                $socket->close();

                continue;
            }
            try {
                $this->serve($socket, $ip, $tls, $handler, $errorPage);
            } catch (\Throwable $error) {
                // one connection that cannot be served must not stop the server accepting the next
                $this->logger->error('an HTTP connection could not be served: ' . $error->getMessage(), ['exception' => $error]);
                $socket->close();
            }
        }
    }

    /** @param Closure(int, ?string): Response $errorPage */
    private function serve(Socket $socket, string $ip, bool $tls, RequestHandler $handler, Closure $errorPage): void
    {
        $id = ++$this->nextId;
        $connection = new Http1Connection(
            $id,
            $socket,
            $tls,
            $handler,
            $errorPage,
            $this->logger,
            $this->limits->headerBytes,
            $this->limits->bodyBytes,
            (float) $this->limits->streamTimeout,
            (float) $this->limits->connectionTimeout,
            $this->acquire(...),
            $this->release(...),
        );
        $this->connections[$id] = $connection;
        if ($ip !== '') {
            $this->perIp[$ip] = ($this->perIp[$ip] ?? 0) + 1;
        }
        async(function () use ($connection, $id, $ip): void {
            try {
                $connection->run();
            } finally {
                unset($this->connections[$id]);
                if ($ip !== '' && --$this->perIp[$ip] === 0) {
                    unset($this->perIp[$ip]);
                }
            }
        });
    }

    private function acquire(): void
    {
        if ($this->handling < $this->limits->concurrentRequests) {
            ++$this->handling;

            return;
        }
        /** @var Suspension<null> $suspension */
        $suspension = EventLoop::getSuspension();
        $this->waiting->enqueue($suspension);
        $suspension->suspend(); // the slot is handed over by release()
    }

    private function release(): void
    {
        if (!$this->waiting->isEmpty()) {
            $this->waiting->dequeue()->resume(null); // the slot goes to the next one waiting

            return;
        }
        --$this->handling;
    }

    /** A plain page for an error status. */
    public static function errorPage(int $status, ?string $reason): Response
    {
        $phrase = Status::reason($status);
        $title = htmlspecialchars(trim("{$status} {$phrase}"));
        $detail = $reason === null ? '' : '<p>' . htmlspecialchars($reason) . '</p>';

        return new Response($status, ['content-type' => 'text/html; charset=utf-8', 'cache-control' => 'no-store'], "<!doctype html>\n<html><head><title>{$title}</title></head><body><h1>{$title}</h1>{$detail}</body></html>\n");
    }
}
