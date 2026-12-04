<?php

declare(strict_types=1);

namespace Raphp\WebSocket;

use Closure;
use LogicException;
use Psr\Log\LoggerInterface;
use Raphp\Http\HttpServer;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;
use Raphp\Socket\Socket;

/**
 * A WebSocket endpoint on the HTTP server (P7.2; Raphp's own RFC 6455 since P10.4, D95): the handler gets a
 * {@see WebSocketClient} and the upgrade `Request`, and runs for as long as it likes; when it returns, the connection is
 * closed (1000). Mount it with `HttpServer::websocket('/path', $endpoint)`.
 *
 * - A handshake with an `Origin` header is taken only if the origin is listed (browsers send one; programs do not).
 * - A handler that throws is logged and its connection closed with 1011; the server carries on.
 * - When the server stops, every connection is closed with 1001 (going away).
 * - Sending (`sendText`, `sendBinary`) waits until the socket has taken the message, so a peer that does not read
 *   holds up its sender, not the server's memory. To send to many, use {@see Broadcaster}.
 * - No extension is agreed, so no compression (a compressed message can expand far past its size on the wire).
 */
final class WebSocketEndpoint implements RequestHandler
{
    private const string GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    private ?HttpServer $server = null;

    private int $nextId = 0;

    /** @var array<int, WebSocketClient> */
    private array $clients = [];

    private bool $stopping = false;

    /**
     * @param Closure(WebSocketClient, Request): void $handler
     * @param list<string> $origins the `Origin` values accepted (`https://example.org`); requests without one are taken
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly Closure $handler,
        private readonly array $origins = [],
        private readonly WebSocketLimits $limits = new WebSocketLimits(),
    ) {}

    /** @internal for {@see HttpServer}: an endpoint serves one server */
    public function bind(HttpServer $server): void
    {
        if ($this->server !== null && $this->server !== $server) {
            throw new LogicException('a WebSocket endpoint is mounted on one server only');
        }
        $this->server = $server;
        $this->stopping = false;
    }

    /** @internal for {@see HttpServer}: closes every connection as going away (1001) */
    public function stop(): void
    {
        $this->stopping = true;
        foreach ($this->clients as $client) {
            $client->close(WebSocketCloseCode::GOING_AWAY, 'the server is stopping');
        }
    }

    public function handleRequest(Request $request): Response
    {
        if ($this->stopping) {
            return self::refuse(503, 'Service unavailable');
        }
        $origin = $request->getHeader('origin');
        if ($origin !== null && !in_array($origin, $this->origins, true)) {
            return self::refuse(403, 'Origin not allowed');
        }
        $tokens = static fn(?string $value): array => array_map('trim', explode(',', strtolower($value ?? '')));
        if ($request->getMethod() !== 'GET' || !in_array('websocket', $tokens($request->getHeader('upgrade')), true) || !in_array('upgrade', $tokens($request->getHeader('connection')), true)) {
            return self::refuse(400, 'A WebSocket handshake is a GET with "Upgrade: websocket" and "Connection: Upgrade"');
        }
        if ($request->getHeader('sec-websocket-version') !== '13') {
            $response = self::refuse(426, 'Only WebSocket version 13 is spoken');
            $response->setHeader('sec-websocket-version', '13');

            return $response;
        }
        $key = $request->getHeader('sec-websocket-key') ?? '';
        $decoded = base64_decode($key, true);
        if ($decoded === false || strlen($decoded) !== 16) {
            return self::refuse(400, 'Sec-WebSocket-Key is not 16 bytes in base64');
        }

        $response = new Response(101, [
            'upgrade' => 'websocket',
            'connection' => 'Upgrade',
            'sec-websocket-accept' => base64_encode(sha1($key . self::GUID, true)),
        ]);
        $response->upgrade(function (Socket $socket, Request $request): void {
            $id = ++$this->nextId;
            $client = new WebSocketClient($id, $socket, $this->limits, $this->logger);
            $this->clients[$id] = $client;
            $client->onClose(function (int $id): void {
                unset($this->clients[$id]);
            });
            try {
                ($this->handler)($client, $request);
                if (!$client->isClosed()) {
                    $client->close();
                }
            } catch (\Throwable $error) {
                $this->logger->error('a WebSocket handler failed: ' . $error->getMessage(), ['exception' => $error]);
                if (!$client->isClosed()) {
                    $client->close(WebSocketCloseCode::UNEXPECTED_SERVER_ERROR, 'the server failed');
                }
            }
        });

        return $response;
    }

    private static function refuse(int $status, string $reason): Response
    {
        return new Response($status, ['content-type' => 'text/plain; charset=utf-8', 'connection' => 'close'], "{$reason}\n");
    }
}
