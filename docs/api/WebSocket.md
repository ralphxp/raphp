# `Raphp\WebSocket`

Generated from the code; do not edit by hand ([index](README.md)).

## Broadcaster

`final class Raphp\WebSocket\Broadcaster`

Sends messages to many WebSocket connections without letting a slow one hold up the others or the server's memory.

Each connection has its own queue, sent in order by its own fiber. A connection whose queue (the message being
written included) would pass `queueBytes` is closed with 1008 ("the client did not keep up") and dropped, and its
queue with it. A closed connection is dropped by itself.

(Amp's WebsocketClientGateway, used before P10.4, queued without a limit: F81.)

### Broadcaster::__construct()

```php
public function __construct(public readonly int $queueBytes = 4194304)
```

### Broadcaster::add()

```php
public function add(Raphp\WebSocket\WebSocketClient $client): void
```

### Broadcaster::sendText()

```php
public function sendText(string $data, array $except = []): int
```

Queues a text message for every connection but those excepted; returns how many it was queued for.

- `@param` list<int> $except connection ids

### Broadcaster::sendBinary()

```php
public function sendBinary(string $data, array $except = []): int
```

- `@param` list<int> $except connection ids

### Broadcaster::queuedBytes()

```php
public function queuedBytes(int $clientId): int
```

The bytes held for one connection, the message being written included; 0 for one not here.

### Broadcaster::clientIds()

```php
public function clientIds(): array
```

- `@return` list<int> the connections held, in the order added

### Broadcaster::count()

```php
public function count(): int
```

## WebSocketClient

`class Raphp\WebSocket\WebSocketClient`

One WebSocket connection (RFC 6455): on the server side, or on the client side as its subclass
`WebSocketConnection` (P10.7): `receive()` gives whole messages, `sendText()` and
`sendBinary()` send them, `close()` ends the connection with a code. A peer that stops answering pings is taken as
gone; one that sends too much, too fast, or breaks the protocol is closed with the code for it.

### WebSocketClient::__construct()

```php
public function __construct(
    private readonly int $id,
    private readonly Raphp\Socket\Socket $socket,
    private readonly Raphp\WebSocket\WebSocketLimits $limits,
    private readonly Psr\Log\LoggerInterface $logger,
    private readonly bool $clientSide = false,
)
```

### WebSocketClient::getId()

```php
public function getId(): int
```

### WebSocketClient::getRemoteAddress()

```php
public function getRemoteAddress(): Raphp\Socket\SocketAddress
```

### WebSocketClient::getLocalAddress()

```php
public function getLocalAddress(): Raphp\Socket\SocketAddress
```

### WebSocketClient::getTlsInfo()

```php
public function getTlsInfo(): ?Raphp\Socket\TlsInfo
```

### WebSocketClient::receive()

```php
public function receive(?Raphp\Async\Cancellation $cancellation = NULL): ?Raphp\WebSocket\WebSocketMessage
```

The next whole message; null once the connection is closed and every message received is taken.

- `@throws` CancelledException when the cancellation is requested first

### WebSocketClient::sendText()

```php
public function sendText(string $data): void
```

- `@throws` WebSocketClosedException when the connection is closed or closing

### WebSocketClient::sendBinary()

```php
public function sendBinary(string $data): void
```

- `@throws` WebSocketClosedException when the connection is closed or closing

### WebSocketClient::close()

```php
public function close(int $code = \Raphp\WebSocket\WebSocketCloseCode::NORMAL_CLOSE, string $reason = ''): void
```

Closes with a code and a reason (at most 123 bytes); returns once the peer answered or the close timed out.

### WebSocketClient::isClosed()

```php
public function isClosed(): bool
```

### WebSocketClient::getCloseInfo()

```php
public function getCloseInfo(): Raphp\WebSocket\WebSocketCloseInfo
```

- `@throws` \LogicException before the connection is closed

### WebSocketClient::onClose()

```php
public function onClose(Closure $onClose): void
```

- `@param` Closure(int, WebSocketCloseInfo): void $onClose called with the id and how it closed; at once if it has

## WebSocketCloseCode

`final class Raphp\WebSocket\WebSocketCloseCode`

The close codes of RFC 6455 section 7.4.

Constants:

- `NORMAL_CLOSE = 1000`
- `GOING_AWAY = 1001`
- `PROTOCOL_ERROR = 1002`
- `UNACCEPTABLE_TYPE = 1003`
- `NONE = 1005`: Never sent: a close frame without a code.
- `ABNORMAL_CLOSE = 1006`: Never sent: the connection ended without a close frame.
- `INCONSISTENT_FRAME_DATA_TYPE = 1007`
- `POLICY_VIOLATION = 1008`
- `MESSAGE_TOO_LARGE = 1009`
- `EXPECTED_EXTENSION_MISSING = 1010`
- `UNEXPECTED_SERVER_ERROR = 1011`

## WebSocketCloseInfo

`final readonly class Raphp\WebSocket\WebSocketCloseInfo`

How a WebSocket connection closed: the code and reason, and whether the other side closed it.

### WebSocketCloseInfo::__construct()

```php
public function __construct(private int $code, private string $reason, private bool $byPeer)
```

### WebSocketCloseInfo::getCode()

```php
public function getCode(): int
```

### WebSocketCloseInfo::getReason()

```php
public function getReason(): string
```

### WebSocketCloseInfo::isByPeer()

```php
public function isByPeer(): bool
```

True when the other side closed the connection (or it was lost); false when this side did, for whatever cause.

## WebSocketClosedException

`final class Raphp\WebSocket\WebSocketClosedException` extends `Raphp\Stream\ClosedException`

A message sent on a WebSocket connection that is closed or closing.

## WebSocketConnection

`final class Raphp\WebSocket\WebSocketConnection` extends `Raphp\WebSocket\WebSocketClient`

A WebSocket connection this process opened (`WebSocketConnector`, plan P10.7): the same as the server side's,
with its frames masked as a client's must be, and the headers of the server's handshake answer.

### WebSocketConnection::__construct()

```php
public function __construct(
    int $id,
    Raphp\Socket\Socket $socket,
    Raphp\WebSocket\WebSocketLimits $limits,
    Psr\Log\LoggerInterface $logger,
    private readonly array $responseHeaders,
)
```

- `@param` array<string, list<string>> $responseHeaders lowercase name => values

### WebSocketConnection::getResponseHeader()

```php
public function getResponseHeader(string $name): ?string
```

A header of the server's handshake answer; null when it sent none.

## WebSocketConnector

`final class Raphp\WebSocket\WebSocketConnector`

Opens WebSocket connections (`ws://`, `wss://`; plan P7.4, Raphp's own since P10.7): one connect attempt within
`connectTimeout` (the TLS handshake and the WebSocket handshake included), the `WebSocketLimits` (pings, so a
server that is gone is noticed; message and rate limits), no compression, and one exception that names the URL.

A connection that is not read from stops reading its socket once a few messages wait, so the server is held up, not
this process's memory.

### WebSocketConnector::__construct()

```php
public function __construct(
    private readonly Raphp\WebSocket\WebSocketLimits $limits = new \Raphp\WebSocket\WebSocketLimits(),
    private readonly float $connectTimeout = 10.0,
    ?Raphp\Socket\ClientTlsContext $tls = NULL,
    private readonly Raphp\Network\Network $network = new \Raphp\Network\SocketNetwork(),
    private readonly Psr\Log\LoggerInterface $logger = new \Psr\Log\NullLogger(),
)
```

### WebSocketConnector::connect()

```php
public function connect(string $url, array $headers = [], ?Raphp\Async\Cancellation $cancellation = NULL): Raphp\WebSocket\WebSocketConnection
```

- `@param` array<string, string> $headers more headers for the handshake (`origin`, `authorization`)
- `@throws` NetworkException when the URL is not a WebSocket address, or the connection or its handshake fails
- `@throws` CancelledException when the cancellation comes first

## WebSocketEndpoint

`final class Raphp\WebSocket\WebSocketEndpoint` implements `Raphp\Http\Server\RequestHandler`

A WebSocket endpoint on the HTTP server (P7.2; Raphp's own RFC 6455 since P10.4, D95): the handler gets a
`WebSocketClient` and the upgrade `Request`, and runs for as long as it likes; when it returns, the connection is
closed (1000). Mount it with `HttpServer::websocket('/path', $endpoint)`.

- A handshake with an `Origin` header is taken only if the origin is listed (browsers send one; programs do not).
- A handler that throws is logged and its connection closed with 1011; the server carries on.
- When the server stops, every connection is closed with 1001 (going away).
- Sending (`sendText`, `sendBinary`) waits until the socket has taken the message, so a peer that does not read
  holds up its sender, not the server's memory. To send to many, use `Broadcaster`.
- No extension is agreed, so no compression (a compressed message can expand far past its size on the wire).

### WebSocketEndpoint::__construct()

```php
public function __construct(
    private readonly Psr\Log\LoggerInterface $logger,
    private readonly Closure $handler,
    private readonly array $origins = [],
    private readonly Raphp\WebSocket\WebSocketLimits $limits = new \Raphp\WebSocket\WebSocketLimits(),
)
```

- `@param` Closure(WebSocketClient, Request): void $handler
- `@param` list<string> $origins the `Origin` values accepted (`https://example.org`); requests without one are taken

### WebSocketEndpoint::handleRequest()

```php
public function handleRequest(Raphp\Http\Server\Request $request): Raphp\Http\Server\Response
```

## WebSocketLimits

`final readonly class Raphp\WebSocket\WebSocketLimits`

The limits of one side of a WebSocket, a `WebSocketEndpoint` (server) or a `WebSocketConnector` (client).
Sizes are bytes, times seconds.

- `messageBytes`: the largest message (and frame) taken from the peer; a larger one closes the connection with 1009.
- `heartbeatSeconds`, `missedPings`: a ping every `heartbeatSeconds` while the peer is quiet; after `missedPings`
  pings with no answer the peer is taken as gone and the connection closed. A dropped peer is noticed within about
  `heartbeatSeconds * (missedPings + 1)`.
- `bytesPerSecond`, `framesPerSecond`: past either, reading from the peer pauses until the next second.
- `closeSeconds`: how long a close waits for the peer's own close frame.

### WebSocketLimits::__construct()

```php
public function __construct(
    public int $messageBytes = 1048576,
    public int $heartbeatSeconds = 10,
    public int $missedPings = 3,
    public int $bytesPerSecond = 8388608,
    public int $framesPerSecond = 10000,
    public float $closeSeconds = 3.0,
)
```

## WebSocketMessage

`final readonly class Raphp\WebSocket\WebSocketMessage`

A whole message received on a WebSocket connection: text (valid UTF-8) or binary.

### WebSocketMessage::__construct()

```php
public function __construct(private string $data, private bool $binary)
```

### WebSocketMessage::buffer()

```php
public function buffer(): string
```

### WebSocketMessage::isBinary()

```php
public function isBinary(): bool
```

### WebSocketMessage::isText()

```php
public function isText(): bool
```
