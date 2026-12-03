<?php

declare(strict_types=1);

namespace Raphp\WebSocket;

use Amp\Http\HttpStatus;
use Amp\Http\Server\HttpServer as AmpHttpServer;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Amp\Websocket\Server\Rfc6455ClientFactory;
use Amp\Websocket\Server\Websocket;
use Amp\Websocket\Server\WebsocketClientHandler;
use Amp\Websocket\WebsocketClient;
use Closure;
use LogicException;
use Psr\Log\LoggerInterface;
use Raphp\WebSocket\Internal\OriginAcceptor;
use Raphp\WebSocket\Internal\Parts;

/**
 * A WebSocket endpoint on the HTTP server (P7.2), over amphp/websocket-server, Amp-native: the handler gets Amp's
 * `WebsocketClient` and the upgrade `Request`, and runs for as long as it likes; when it returns, the connection is
 * closed (1000). Mount it with `HttpServer::websocket('/path', $endpoint)`.
 *
 * - A handshake with an `Origin` header is taken only if the origin is listed (browsers send one; programs do not).
 * - A handler that throws is logged and its connection closed with 1011; the server carries on.
 * - When the server stops, every connection is closed with 1001 (going away).
 * - Sending (`sendText`, `sendBinary`) waits until the socket has taken the message, so a peer that does not read
 *   holds up its sender, not the server's memory. To send to many, use {@see Broadcaster}.
 * - No compression (a compressed message can expand far past its size on the wire).
 */
final class WebSocketEndpoint implements RequestHandler
{
    private ?Websocket $websocket = null;

    /**
     * @param Closure(WebsocketClient, Request): void $handler
     * @param list<string> $origins the browser origins taken, as sent (`https://example.org`, `http://localhost:8080`)
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly Closure $handler,
        private readonly array $origins = [],
        private readonly WebSocketLimits $limits = new WebSocketLimits(),
    ) {}

    /**
     * Called by `HttpServer::start()`: Amp's endpoint needs the server it runs on, to close its connections when the
     * server stops.
     *
     * @internal
     */
    public function bind(AmpHttpServer $server): void
    {
        if ($this->websocket !== null) {
            throw new LogicException('a WebSocket endpoint is mounted on one server only');
        }
        $handler = $this->handler;
        $this->websocket = new Websocket(
            $server,
            $this->logger,
            new OriginAcceptor($this->origins),
            new readonly class ($handler) implements WebsocketClientHandler {
                /** @param Closure(WebsocketClient, Request): void $handler */
                public function __construct(private Closure $handler) {}

                public function handleClient(WebsocketClient $client, Request $request, Response $response): void
                {
                    ($this->handler)($client, $request);
                }
            },
            null,
            new Rfc6455ClientFactory(
                heartbeatQueue: Parts::heartbeat($this->limits),
                rateLimit: Parts::rateLimit($this->limits),
                parserFactory: Parts::parser($this->limits),
                closePeriod: $this->limits->closeSeconds,
            ),
        );
    }

    public function handleRequest(Request $request): Response
    {
        if ($this->websocket === null) {
            return new Response(HttpStatus::SERVICE_UNAVAILABLE, ['content-type' => 'text/plain; charset=utf-8'], "Service unavailable\n");
        }

        return $this->websocket->handleRequest($request);
    }
}
