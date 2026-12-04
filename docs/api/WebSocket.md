# `Raphp\WebSocket`

Generated from the code; do not edit by hand ([index](README.md)).

## Broadcaster

`final class Raphp\WebSocket\Broadcaster`

Sends messages to many WebSocket connections without letting a slow one hold up the others or the server's memory.

Each connection has its own queue, sent in order by its own fiber. A connection whose queue (the message being
written included) would pass `queueBytes` is closed with 1008 ("the client did not keep up") and dropped, and its
queue with it. A closed connection is dropped by itself.

Amp's own WebsocketClientGateway queues without a limit: a client that stops reading makes it hold every message
sent to it (F81).

### Broadcaster::__construct()

```php
public function __construct(public readonly int $queueBytes = 4194304)
```

### Broadcaster::add()

```php
public function add(Amp\Websocket\WebsocketClient $client): void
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

## WebSocketConnector

`final readonly class Raphp\WebSocket\WebSocketConnector`

Opens WebSocket connections (`ws://`, `wss://`) over amphp/websocket-client, Amp-native: it returns Amp's
`WebsocketConnection`. What it adds over Amp's defaults: the `WebSocketLimits` (Amp's client sends no pings,
so it would never notice a server that is gone), one connect attempt within `connectTimeout`, no compression, and
one exception that names the URL.

A connection that is not read from stops reading its socket (Amp hands messages over one at a time), so the server
is held up, not this process's memory.

### WebSocketConnector::__construct()

```php
public function __construct(
    private Raphp\WebSocket\WebSocketLimits $limits = new \Raphp\WebSocket\WebSocketLimits(),
    private float $connectTimeout = 10.0,
    ?Raphp\Socket\ClientTlsContext $tls = NULL,
)
```

- `@param` ?ClientTlsContext $tls for `wss://`: the authorities trusted (`Tls::client()`); the system's by default

### WebSocketConnector::connect()

```php
public function connect(string $url, array $headers = [], ?Raphp\Async\Cancellation $cancellation = NULL): Amp\Websocket\Client\WebsocketConnection
```

- `@param` array<non-empty-string, string> $headers sent with the handshake
- `@throws` NetworkException
- `@throws` CancelledException

## WebSocketEndpoint

`final class Raphp\WebSocket\WebSocketEndpoint` implements `Amp\Http\Server\RequestHandler`

A WebSocket endpoint on the HTTP server (P7.2), over amphp/websocket-server, Amp-native: the handler gets Amp's
`WebsocketClient` and the upgrade `Request`, and runs for as long as it likes; when it returns, the connection is
closed (1000). Mount it with `HttpServer::websocket('/path', $endpoint)`.

- A handshake with an `Origin` header is taken only if the origin is listed (browsers send one; programs do not).
- A handler that throws is logged and its connection closed with 1011; the server carries on.
- When the server stops, every connection is closed with 1001 (going away).
- Sending (`sendText`, `sendBinary`) waits until the socket has taken the message, so a peer that does not read
  holds up its sender, not the server's memory. To send to many, use `Broadcaster`.
- No compression (a compressed message can expand far past its size on the wire).

### WebSocketEndpoint::__construct()

```php
public function __construct(
    private readonly Psr\Log\LoggerInterface $logger,
    private readonly Closure $handler,
    private readonly array $origins = [],
    private readonly Raphp\WebSocket\WebSocketLimits $limits = new \Raphp\WebSocket\WebSocketLimits(),
)
```

- `@param` Closure(WebsocketClient, Request): void $handler
- `@param` list<string> $origins the browser origins taken, as sent (`https://example.org`, `http://localhost:8080`)

### WebSocketEndpoint::handleRequest()

```php
public function handleRequest(Amp\Http\Server\Request $request): Amp\Http\Server\Response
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
