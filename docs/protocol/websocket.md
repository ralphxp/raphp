# WebSocket (PHP), plan P7.4

`Raphp\WebSocket`: an endpoint on the HTTP server (P7.2), a connector for the client side, and a broadcaster; Raphp's own since P10.4 (server) and P10.7 (client); amphp/websocket-server and -client before. Both sides have the same methods (`WebSocketClient` on the server, `WebSocketConnection` on the client).

```php
$room = new Broadcaster(queueBytes: 1024 * 1024);
$endpoint = new WebSocketEndpoint($logger, static function (WebSocketClient $client, Request $request) use ($room): void {
    $room->add($client);
    while ($message = $client->receive()) {
        $room->sendText($message->buffer(), except: [$client->getId()]);
    }
}, origins: ['http://localhost:8080']);
$server->websocket('/chat', $endpoint);   // before $server->start()

$connection = (new WebSocketConnector())->connect('ws://127.0.0.1:8080/chat');
$connection->sendText('hello');
$reply = $connection->receive()?->buffer();
$connection->close();
```

## Limits (`WebSocketLimits`, both sides)

| Limit | Default | When passed |
|---|---|---|
| `messageBytes` | 1 MiB (also the frame limit) | the connection is closed with **1009**. The sender's write may fail first (the close arrives mid-message). Amp marks this close, like any caused by the peer's bad input, as `isByPeer()` (F82) |
| `heartbeatSeconds`, `missedPings` | 10, 3 | a ping every `heartbeatSeconds` while the peer is quiet; after `missedPings` unanswered the peer is taken as gone and the connection closed. Tested at 1 and 1: a silent peer closed within 4.5 s |
| `bytesPerSecond`, `framesPerSecond` | 8 MiB, 10,000 | reading from the peer pauses until the next second |
| `closeSeconds` | 3 s | how long a close waits for the peer's close frame |

Amp's client side sends no pings by default, so it would never notice a server that has gone; the connector sends them.

## The endpoint (server)

- The handler gets the connection and the upgrade request and runs as long as it likes; when it returns, the connection is closed with **1000**.
- **Origins:** a handshake with no `Origin` header (a program) is taken; one with an `Origin` (a browser) only if the origin is listed, otherwise **403**. So a web page from elsewhere cannot open a WebSocket to a local Raphp server unless allowed (cross-site WebSocket hijacking).
- A handler that throws is logged and its connection closed with **1011**; the server carries on.
- When the server stops, every connection is closed with **1001** (going away).
- No compression on either side (a compressed message can expand far past its size on the wire).
- An endpoint is mounted once, on one server.

## Sending and back-pressure

- `sendText` and `sendBinary` on a connection return once the socket has taken the message: a peer that does not read holds up its sender, not memory.
- Receiving: a connection that is not read from stops reading its socket (Amp hands messages over one at a time), so the peer is held up by TCP.
- **Closing with a message left unread waits the whole `closeSeconds`** (F83): the connection is not reading, so it does not see the peer's close reply (measured: 3.00 s, against 0.00 s after reading). Keep a reader running while closing: `$reading = async(fn() => …receive() until null); $connection->close(); $reading->await();`.
- **`Broadcaster`** sends to many connections, each with its own queue and fiber, in order. A connection whose queue (the message being written included) would pass `queueBytes` (4 MiB by default) is closed with **1008** ("the client did not keep up") and dropped with its queue. A closed connection leaves by itself. Measured with a 1 MiB budget, 64 KiB messages: a client that stopped reading was dropped at message 43 (the kernel's socket buffers took about 1.7 MiB first), its queue never past 1 MiB, the server's memory 185 KiB larger after sending 25 MiB to a reading client, which got all 400 messages.
- Amp's own `WebsocketClientGateway` queues without a limit (F81); do not use it.

## Errors

The connector throws `Raphp\Network\NetworkException` naming the URL: an address that is not `ws://` or `wss://`, a refused handshake (the status is in the message, e.g. 403), or no connection (one attempt, so a refusal is immediate). A cancel is `Raphp\Async\CancelledException`.

## TLS (`wss://`, P8.1)

An endpoint on an address exposed with TLS (`HttpServer::expose($address, Tls::server(...))`) is served as `wss://`. `WebSocketConnector(tls: Tls::client($caFile))` trusts a private CA or a self-signed certificate; by default the system's authorities (`tier3.md`). Tested: an echo over `wss://` with a self-signed certificate, and the http-server example's feed with `--tls`.
