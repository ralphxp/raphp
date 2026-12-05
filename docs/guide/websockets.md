# WebSockets

A WebSocket is a connection that stays open, so the server and the client can both send messages at any time. In
Raphp, a WebSocket endpoint is a route on the [HTTP server](routing.md), and `WebSocketConnector` is the client side.

## An echo endpoint

This program serves an echo endpoint, connects to it, sends one message and prints the answer:

```php
<?php

declare(strict_types=1);

use Raphp\Http\Server\Request;
use Raphp\WebSocket\WebSocketClient;
use Raphp\Core\Kernel;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Http\HttpServer;
use Raphp\WebSocket\WebSocketConnector;
use Raphp\WebSocket\WebSocketEndpoint;

require __DIR__ . '/../../vendor/autoload.php';

$logger = (new LoggerFactory())->create(LogLevel::Warning);
$server = new HttpServer($logger);
$server->websocket('/echo', new WebSocketEndpoint(
    $logger,
    static function (WebSocketClient $client, Request $request): void {
        while ($message = $client->receive()) {
            $client->sendText('echo: ' . $message->buffer());
        }
    },
    origins: ['http://localhost:8080'],
));
$server->expose('127.0.0.1:0');
$kernel = new Kernel($logger);
$server->attach($kernel);

exit($kernel->run(static function (Kernel $kernel) use ($server): void {
    $server->start();
    $url = 'ws://' . $server->addresses()[0] . '/echo';

    $connection = (new WebSocketConnector())->connect($url);
    $connection->sendText('hello');
    echo $connection->receive()?->buffer(), "\n";      // echo: hello
    $connection->close();
    $kernel->stop();
}));
```

- `HttpServer::websocket()` mounts the endpoint as a `GET` route, before `start()`. The pattern follows the
  [routing](routing.md#what-a-pattern-may-contain) rules.
- The handler gets a `Raphp\WebSocket\WebSocketClient` (the connection) and the upgrade `Request` (its headers, its
  [route parameters](routing.md#route-parameters)).
- The handler runs for as long as the connection is open. Each connection has its own fiber, so a waiting handler
  does not hold up others.

## Handling messages

`$client->receive()` waits for the next message and returns `null` when the connection is closed. Read the message
with `$message->buffer()`; `$message->isBinary()` tells text from binary.

Send with `$client->sendText($string)` or `$client->sendBinary($string)`. Sending waits until the socket has taken
the message, so a client that does not read slows down its sender, not the server's memory.

When the handler returns, the connection is closed with code 1000. If the handler throws, the error is logged and the
connection is closed with 1011; the server carries on.

To ignore what clients send but keep the connection open, still read until `null`, as
`examples/http-server/src/Feed.php` does:

```php
/** The endpoint's handler: runs for as long as the connection is open. */
public function handle(WebSocketClient $client, Request $request): void
{
    $client->sendText(self::json(['type' => 'hello', 'stats' => $this->stats->snapshot($this->broadcaster->count() + 1)]));
    $this->broadcaster->add($client);
    while ($client->receive() !== null) {
    }
}
```

## Broadcasting

To send one message to many connections, use `Raphp\WebSocket\Broadcaster`. Each connection gets its own queue, so a
slow one does not hold up the others. A chat room:

```php
use Raphp\WebSocket\Broadcaster;

$room = new Broadcaster(queueBytes: 1024 * 1024);
$server->websocket('/chat', new WebSocketEndpoint($logger, static function (WebSocketClient $client, Request $request) use ($room): void {
    $room->add($client);
    while ($message = $client->receive()) {
        $room->sendText($message->buffer(), except: [$client->getId()]);
    }
}));
```

- `add()` registers a connection. A closed connection leaves by itself.
- `sendText()` and `sendBinary()` queue the message for every connection (except the ids in `except`) and return at
  once, with the number of connections it was queued for.
- A connection whose queue would pass `queueBytes` (4 MiB by default) is closed with 1008 ("the client did not keep
  up") and dropped. `examples/http-server` uses 256 KiB, so a browser tab that stops reading is dropped quickly.
- `count()` and `clientIds()` tell you who is connected.

The feed in `examples/http-server/src/Feed.php` sends a stats message every second to every page with a timer:

```php
$this->timer ??= EventLoop::unreference(EventLoop::repeat(1.0, function (): void {
    $this->broadcaster->sendText(self::json(['type' => 'stats', 'stats' => $this->stats->snapshot($this->broadcaster->count())]));
}));
```

## Allowed origins

A browser sends an `Origin` header with the handshake; other programs usually do not. The endpoint:

- accepts a handshake **without** `Origin`;
- accepts one **with** `Origin` only if it is in `origins`, written exactly as the browser sends it
  (`https://example.org`, `http://localhost:8080`);
- refuses any other with **403**.

With no `origins`, no browser page can connect. This stops a web page on another site from opening a WebSocket to
your local server. List the origin your own page is served from.

## Limits and timeouts

Pass a `Raphp\WebSocket\WebSocketLimits` as the endpoint's fourth argument, or to `WebSocketConnector`:

| Limit | Default | What it does |
|---|---|---|
| `messageBytes` | 1 MiB | largest message (and frame) accepted; a larger one closes the connection with 1009 |
| `heartbeatSeconds` | 10 | a ping is sent this often while the peer is quiet |
| `missedPings` | 3 | after this many unanswered pings, the peer is taken as gone and the connection closed |
| `bytesPerSecond` | 8 MiB | past it, reading from the peer pauses until the next second |
| `framesPerSecond` | 10,000 | same, counted in frames |
| `closeSeconds` | 3.0 | how long a close waits for the peer's own close frame |

A peer that disappears without closing is noticed within about `heartbeatSeconds * (missedPings + 1)`, 40 s by
default. Messages are never compressed.

## Closing on shutdown

When the server stops (`$server->stop()`, or the kernel's shutdown with `attach()`), every open connection is closed
with **1001** ("going away"). Handlers then see `receive()` return `null` and end. A client saw
`1001 Server shutting down` one millisecond after `stop()`.

If something else feeds your connections, such as the feed's timer, stop it in a shutdown hook as well. See
[lifecycle](lifecycle.md).

## The client side

`Raphp\WebSocket\WebSocketConnector` opens `ws://` and `wss://` connections and returns a `Raphp\WebSocket\WebSocketConnection`,
which has the same `receive()`, `sendText()` and `close()`:

```php
use Raphp\Network\NetworkException;
use Raphp\WebSocket\WebSocketConnector;

$connector = new WebSocketConnector();
try {
    $connection = $connector->connect('ws://127.0.0.1:8080/chat', ['origin' => 'http://localhost:8080']);
} catch (NetworkException $error) {
    // not ws:// or wss://, refused (the status is in the message), or no connection
}
```

- The second argument holds extra handshake headers.
- `new WebSocketConnector(connectTimeout: 5.0)` changes the connect timeout (10 s by default, one attempt).
- For `wss://` with a private or self-signed certificate, pass `tls: Tls::client($caFile)`. See
  [HTTP client](http-client.md#tls-trust).
- The connector sends pings too, so it notices a server that has gone.

> **Warning:** Closing a connection while a message is waiting unread takes the whole `closeSeconds` (3 s), because
> the connection is not reading and does not see the server's close reply. Keep reading while you close: start a
> fiber that calls `receive()` until `null`, then call `close()`.

## Serving over TLS

An endpoint on an address exposed with TLS (`$server->expose($address, Tls::server($cert, $key))`) is served as
`wss://`. See [networking](networking.md).

## See also

- [`WebSocketEndpoint`](../api/WebSocket.md#websocketendpoint), [`Broadcaster`](../api/WebSocket.md#broadcaster),
  [`WebSocketConnector`](../api/WebSocket.md#websocketconnector) in the API reference.
