<?php

declare(strict_types=1);

namespace Raphp\Http;

use Closure;
use LogicException;
use Psr\Log\LoggerInterface;
use Raphp\Core\Kernel;
use Raphp\Http\Internal\CompressResponses;
use Raphp\Http\Internal\ErrorBoundary;
use Raphp\Http\Server\ClosureRequestHandler;
use Raphp\Http\Server\Middleware;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;
use Raphp\Http\Server\Server;

use function Raphp\Http\Server\stackMiddleware;

use Raphp\Network\NetworkException;
use Raphp\Socket\ServerSocket;
use Raphp\Socket\ServerTlsContext;
use Raphp\WebSocket\WebSocketEndpoint;
use Throwable;

/**
 * An HTTP server for a Raphp application (plan P7.2, `docs/protocol/http.md`), on Raphp's own HTTP/1.1 core since P10.4
 * and HTTP/2 since P10.6 ({@see Server}: `h2` by ALPN over TLS, prior knowledge in the clear).
 *
 * ```php
 * $server = new HttpServer($logger);
 * $server->route('GET', '/files/{id}', static fn (Request $request) => new Response(body: Router::parameters($request)['id']));
 * $server->expose('127.0.0.1:8080');
 * $server->attach($kernel);   // stopped in order at shutdown
 * $server->start();
 * ```
 *
 * Middleware (`Raphp\Http\Server\Middleware`, the interface Amp's had, O13) runs in the order added, the first outermost. Every
 * handler sits inside an error boundary: one that throws is logged and answered 500, and the server carries on.
 * Stopping stops accepting, then lets the requests in flight finish; the kernel's shutdown budget bounds that wait.
 */
final class HttpServer
{
    private readonly Router $router;

    /** @var list<Middleware> */
    private array $middleware = [];

    /** @var list<array{string, ?ServerTlsContext, bool}> address, TLS, reusePort */
    private array $exposed = [];

    /** @var list<array{ServerSocket, bool}> */
    private array $adopted = [];

    /** @var list<WebSocketEndpoint> */
    private array $websockets = [];

    private ?Server $server = null;

    private ?ErrorPages $errorPages = null;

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
    /**
     * The routes, in the order they were added, with their names.
     *
     * @return list<array{method: string, pattern: string, name: ?string}>
     */
    public function routes(): array
    {
        return $this->router->routes();
    }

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

    /**
     * Answers errors with `$pages` (plan P11.4): exceptions, `HttpErrorException`s and paths with no route, as HTML or
     * JSON, the application's own pages if it has them, from handlers and middleware alike. Without it, errors are
     * answered in plain text. Before `start()`.
     */
    public function useErrorPages(ErrorPages $pages): void
    {
        $this->notStarted();
        $this->errorPages = $pages;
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
    public function expose(string $address, ?ServerTlsContext $tls = null, bool $reusePort = false): void
    {
        $this->notStarted();
        $this->exposed[] = [$address, $tls, $reusePort];
    }

    /**
     * Serves on a listener made elsewhere: the one an HTTP process inherited from its master (P10.5). `$tls` says
     * whether it was made with a TLS context.
     */
    public function adopt(ServerSocket $listener, bool $tls = false): void
    {
        $this->notStarted();
        $this->adopted[] = [$listener, $tls];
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
        if ($this->exposed === [] && $this->adopted === []) {
            throw new LogicException('expose an address before starting the server');
        }
        foreach ($this->websockets as $endpoint) {
            $endpoint->bind($this);
        }
        $server = new Server($this->logger, $this->limits);
        foreach ($this->exposed as [$address, $tls, $reusePort]) {
            // an address without a scheme is TCP, as Amp's server took it
            $server->expose(str_contains($address, '://') ? $address : "tcp://{$address}", $tls, $reusePort);
        }
        foreach ($this->adopted as [$listener, $tls]) {
            $server->adopt($listener, $tls);
        }
        try {
            $outer = $this->limits->compression ? [new CompressResponses()] : []; // outermost: what the application's middleware made is compressed
            if ($this->errorPages !== null && $this->middleware !== []) {
                $outer[] = new ErrorBoundary($this->logger, $this->errorPages); // what the application's middleware throws
            }
            $server->start(stackMiddleware($this->router, ...[...$outer, ...$this->middleware, new ErrorBoundary($this->logger, $this->errorPages)]));
        } catch (Throwable $error) {
            throw new NetworkException('the HTTP server cannot listen on ' . implode(', ', array_column($this->exposed, 0)) . ': ' . $error->getMessage(), 0, $error);
        }
        $this->server = $server;
    }

    /** Stops accepting, closes WebSocket connections (1001), and lets the requests in flight finish. */
    public function stop(): void
    {
        $server = $this->server;
        $this->server = null;
        foreach ($this->websockets as $endpoint) {
            $endpoint->stop();
        }
        $server?->stop();
    }

    /** @return list<string> the addresses listened on (`127.0.0.1:43211`) */
    public function addresses(): array
    {
        return array_map(static fn($address): string => (string) $address, $this->server?->getAddresses() ?? []);
    }

    private function notStarted(): void
    {
        if ($this->server !== null) {
            throw new LogicException('the HTTP server has started already');
        }
    }
}
