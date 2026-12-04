<?php

declare(strict_types=1);

namespace Raphp\Http;

use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Driver\DefaultHttpDriverFactory;
use Amp\Http\Server\Middleware;

use function Amp\Http\Server\Middleware\stackMiddleware;

use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\BindContext;
use Closure;
use LogicException;
use Psr\Log\LoggerInterface;
use Raphp\Core\Kernel;
use Raphp\Http\Internal\ErrorBoundary;
use Raphp\Network\NetworkException;
use Raphp\Socket\Internal\AmpTls;
use Raphp\Socket\ServerTlsContext;
use Raphp\WebSocket\WebSocketEndpoint;
use Throwable;

/**
 * An HTTP server for a Raphp application (plan P7.2, `docs/protocol/http.md`), over amphp/http-server.
 *
 * ```php
 * $server = new HttpServer($logger);
 * $server->route('GET', '/files/{id}', static fn (Request $request) => new Response(body: Router::parameters($request)['id']));
 * $server->expose('127.0.0.1:8080');
 * $server->attach($kernel);   // stopped in order at shutdown
 * $server->start();
 * ```
 *
 * Middleware is Amp's own (`Amp\Http\Server\Middleware`, O13), run in the order added, the first outermost. Every
 * handler sits inside an error boundary: one that throws is logged and answered 500, and the server carries on.
 * Stopping stops accepting, then lets the requests in flight finish; the kernel's shutdown budget bounds that wait.
 */
final class HttpServer
{
    private readonly Router $router;

    /** @var list<Middleware> */
    private array $middleware = [];

    /** @var list<array{string, ?ServerTlsContext}> */
    private array $exposed = [];

    /** @var list<WebSocketEndpoint> */
    private array $websockets = [];

    private ?SocketHttpServer $server = null;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ServerLimits $limits = new ServerLimits(),
    ) {
        $this->router = new Router();
    }

    /**
     * Adds a route. The handler is a `RequestHandler` or a closure taking the request and returning the response.
     *
     * @param RequestHandler|Closure(Request): Response $handler
     * @param string|null $name a name to build the route's URL by, with {@see self::urls()}
     *
     * @throws \InvalidArgumentException when the method, pattern or name is not valid, or the route or name exists
     */
    public function route(string $method, string $pattern, RequestHandler|Closure $handler, ?string $name = null): void
    {
        $this->router->add($method, $pattern, $handler instanceof RequestHandler ? $handler : new ClosureRequestHandler($handler), $name);
    }

    /**
     * Builds URLs of this server's named routes (plan P9.5). Routes added later are known too.
     *
     * @param string|null $base the public address, such as `https://example.org` (or `https://example.org/app` behind a
     *                          proxy that serves it under a prefix), for absolute URLs; null for paths only
     * @param UrlSigner|null $signer to make signed URLs
     *
     * @throws \InvalidArgumentException when the base is not an http or https address without a query
     */
    public function urls(?string $base = null, ?UrlSigner $signer = null): UrlGenerator
    {
        return new UrlGenerator($this->router, $base, $signer);
    }

    /**
     * Mounts a WebSocket endpoint at a GET route. Before `start()`; an endpoint is mounted on one server only.
     *
     * @throws \InvalidArgumentException when the pattern is not valid, or the route exists
     */
    public function websocket(string $pattern, WebSocketEndpoint $endpoint): void
    {
        $this->notStarted();
        if (in_array($endpoint, $this->websockets, true)) {
            throw new LogicException('this WebSocket endpoint is mounted already');
        }
        $this->router->add('GET', $pattern, $endpoint);
        $this->websockets[] = $endpoint;
    }

    /** Adds a middleware around every route; the first added is the outermost. Before `start()`. */
    public function addMiddleware(Middleware $middleware): void
    {
        $this->notStarted();
        $this->middleware[] = $middleware;
    }

    /**
     * Listens on an address: `127.0.0.1:8080`, `[::1]:8080`, `0.0.0.0:0` (a free port), or `unix:///path.sock`.
     * With `$tls` (see {@see \Raphp\Network\Tls::server()}) it speaks HTTPS there, and WebSocket over TLS (`wss://`).
     * Before `start()`.
     */
    public function expose(string $address, ?ServerTlsContext $tls = null): void
    {
        $this->notStarted();
        $this->exposed[] = [$address, $tls];
    }

    /** Stops the server when the kernel shuts down (a hook; the kernel's budget bounds the wait for requests in flight). */
    public function attach(Kernel $kernel): void
    {
        $kernel->onShutdown($this->stop(...), 'http');
    }

    /**
     * Starts listening on every exposed address.
     *
     * @throws NetworkException when an address cannot be listened on
     * @throws LogicException when it has already started or nothing is exposed
     */
    public function start(): void
    {
        $this->notStarted();
        if ($this->exposed === []) {
            throw new LogicException('expose an address before starting the server');
        }

        $server = SocketHttpServer::createForDirectAccess(
            $this->logger,
            enableCompression: $this->limits->compression,
            connectionLimit: self::positive($this->limits->connections),
            connectionLimitPerIp: self::positive($this->limits->connectionsPerIp),
            concurrencyLimit: self::positive($this->limits->concurrentRequests),
            httpDriverFactory: new DefaultHttpDriverFactory(
                $this->logger,
                streamTimeout: $this->limits->streamTimeout,
                connectionTimeout: $this->limits->connectionTimeout,
                headerSizeLimit: self::positive($this->limits->headerBytes),
                bodySizeLimit: $this->limits->bodyBytes,
            ),
        );
        foreach ($this->websockets as $endpoint) {
            $endpoint->bind($server);
        }
        try {
            foreach ($this->exposed as [$address, $tls]) {
                // TCP_NODELAY: without it Nagle's algorithm holds a response back until the client's delayed ACK, about
                // 40 ms per request on Linux (measured, F77). A Unix socket has no Nagle, and takes no such option.
                $context = str_starts_with($address, 'unix://') ? new BindContext() : (new BindContext())->withTcpNoDelay();
                $server->expose($address, $tls === null ? $context : $context->withTlsContext(AmpTls::server($tls)));
            }
            $server->start(stackMiddleware($this->router, ...[...$this->middleware, new ErrorBoundary($this->logger)]), new DefaultErrorHandler());
        } catch (Throwable $error) {
            throw new NetworkException('the HTTP server cannot listen on ' . implode(', ', array_column($this->exposed, 0)) . ': ' . $error->getMessage(), 0, $error);
        }
        $this->server = $server;
    }

    /** Stops accepting, then waits for the requests in flight to be answered. Safe to call twice or before start. */
    public function stop(): void
    {
        $server = $this->server;
        $this->server = null;
        $server?->stop();
    }

    /**
     * The addresses it listens on, as bound (a port of 0 shows the one it got). Empty when not started.
     *
     * @return list<string>
     */
    public function addresses(): array
    {
        return array_map(static fn($server): string => (string) $server->getAddress(), $this->server?->getServers() ?? []);
    }

    /**
     * A limit as Amp's types want it; `ServerLimits` has already refused anything below 1.
     *
     * @return positive-int
     */
    private static function positive(int $value): int
    {
        if ($value < 1) {
            throw new LogicException("a server limit of {$value} reached the server");
        }

        return $value;
    }

    private function notStarted(): void
    {
        if ($this->server !== null) {
            throw new LogicException('the HTTP server has started already');
        }
    }
}
