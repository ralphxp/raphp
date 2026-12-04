# Sockets, DNS and TLS

`Raphp\Network\SocketNetwork` opens TCP and Unix socket connections, listens for them, sends UDP datagrams and resolves
host names, all without blocking the event loop. For HTTP use the [HTTP client](http-client.md) or the
[HTTP server](routing.md) instead; for WebSocket see [WebSockets](websockets.md).

## Listening and connecting

```php
<?php

declare(strict_types=1);

use Raphp\Network\SocketNetwork;
use function Raphp\Async\async;

require __DIR__ . '/../../vendor/autoload.php';

$network = new SocketNetwork();

// An echo server that answers in capitals.
$listener = $network->listen('tcp://127.0.0.1:0');           // port 0: a free one
$address = $listener->getAddress()->toString();

async(static function () use ($listener): void {
    while ($socket = $listener->accept()) {
        async(static function () use ($socket): void {
            while (($chunk = $socket->read()) !== null) {
                $socket->write(strtoupper($chunk));
            }
            $socket->close();
        });
    }
});

$client = $network->connect("tcp://{$address}", timeout: 2.0);
$client->write("hello\n");
echo $client->read();                                        // HELLO
$client->close();
$listener->close();
```

- Addresses are URIs: `tcp://host:port` and `unix:///path/to.sock`. Any other scheme throws `NetworkException`.
- The sockets are Raphp's (`Raphp\Socket\Socket`, `Raphp\Socket\ServerSocket`). `read()` and `accept()` suspend the
  current fiber, not the loop, so handle each connection in its own fiber with `async()`, as above.
- `read()` returns `null` when the other side has closed the connection.
- TCP connections and listeners have `TCP_NODELAY` set, so small writes leave at once.
- Sockets you open in the master are never inherited by its workers.

`listen()` takes a `backlog` (default 128). It throws `NetworkException` when the address is in use or not allowed.

## Connect timeouts

[`SocketNetwork::connect()`](../api/Network.md#socketnetworkconnect) takes a `timeout` (default 10 seconds) and an optional `Cancellation`. Every failure is a
`Raphp\Network\NetworkException` that names the address.

The timeout covers the whole connect: resolving the name, trying each of its addresses once in turn, and the TLS
handshake. A refused connection is reported at once (about 10 ms on this machine), and a cancellation ends the
connect wherever it is.

With TLS, the handshake gets what is left of the timeout. A server that accepts but never answers the handshake fails
with `the TLS handshake took longer than 1 s`.

## Resolving host names

```php
print_r($network->resolve('localhost', timeout: 2.0));   // ['127.0.0.1', '::1']
print_r($network->resolve('127.0.0.1'));                 // ['127.0.0.1']: an IP address comes back as it is
```

`resolve()` returns IPv4 addresses, then IPv6, and never blocks the loop. It reads the hosts file first, then asks the
system's nameservers (`/etc/resolv.conf` on Linux and macOS, the network adapters' on Windows) over UDP, and over TCP
when an answer is too long. It applies the `search` domains and the `timeout:`, `attempts:` and `ndots:` options of
`resolv.conf`. Answers are cached for their TTL, and a name that does not exist for 10 seconds. A name with no
address, or no answer in time, throws `NetworkException`.

The resolver is `Raphp\Dns\Resolver`, one per event loop (`Raphp\Network\Dns::resolver()`). To use other
nameservers, give `SocketNetwork` a resolver of its own:

```php
use Raphp\Dns\DnsConfig;
use Raphp\Dns\Resolver;
use Raphp\Dns\StaticConfigLoader;

$network = new SocketNetwork(new Resolver(new StaticConfigLoader(new DnsConfig(['192.0.2.53:53']))));
```

Never call `gethostbyname()` in a Raphp process: it blocks. On a system without `/etc/resolv.conf`, Raphp's resolver
asks `127.0.0.1:53`, as the C library does. Amp's HTTP and WebSocket clients, which Raphp still uses, resolve through
Raphp's resolver too: `SocketNetwork`, the HTTP client and the WebSocket connector install it for you.

## TLS

[`Tls`](../api/Network.md#tls) makes the TLS contexts (`Raphp\Socket\ClientTlsContext`, `ServerTlsContext`): `Tls::server()` for `listen()`, `Tls::client()` for `connect()`. For
development and tests, `SelfSignedCertificate::create()` writes a certificate and key into a directory:

```php
use Raphp\Async\CancelledException;
use Raphp\Socket\SocketException;
use Raphp\Async\TimeoutCancellation;
use Raphp\Network\SelfSignedCertificate;
use Raphp\Network\Tls;

$certificate = SelfSignedCertificate::create(__DIR__ . '/tls');   // the directory must exist

$secure = $network->listen('tcp://127.0.0.1:0', tls: Tls::server($certificate->getCertFile(), $certificate->getKeyFile()));
$port = $secure->getAddress()->getPort();

async(static function () use ($secure): void {
    while ($socket = $secure->accept()) {
        async(static function () use ($socket): void {
            try {
                $socket->setupTls(new TimeoutCancellation(5.0));
                $socket->write('secret hello');
            } catch (SocketException|CancelledException) {
                // a client that does not trust us, or never says hello
            } finally {
                $socket->close();
            }
        });
    }
});

$client = $network->connect("tcp://localhost:{$port}", timeout: 2.0, tls: Tls::client($certificate->getCertFile()));
echo $client->read(), "\n";                                     // secret hello
```

- **Server side.** An accepted socket is not in TLS yet: call `setupTls()` before reading, with a timeout, and catch its
  failures. An uncaught failure in that fiber ends your program.
- **Client side.** `connect()` with `tls:` returns a socket with the handshake done and the server verified. The name
  checked is the host of the address (`localhost` above).
- `Tls::client()` with no argument trusts the system's certificate authorities, found wherever this Linux keeps them.
  Pass a CA file (or a self-signed certificate itself, as above) to trust a private server. Verification cannot be
  turned off.
- `Tls::server()` checks the files at once and throws `NetworkException` naming the file if one is unreadable, not PEM,
  or the key does not match. Pass the certificate chain after the certificate in the same file.
- TLS 1.2 is the oldest version accepted.

`SelfSignedCertificate::create($dir, $names, $days)` makes an ECDSA certificate valid for `localhost`, `127.0.0.1` and
`::1` by default, for 30 days. `key.pem` is written with mode 0600. A browser warns about it, as it should.

## UDP

```php
$server = $network->bindUdp('udp://127.0.0.1:0');
$client = $network->bindUdp('udp://127.0.0.1:0');

$client->send($server->getAddress(), 'ping');
[$from, $data] = $server->receive();
echo "{$data} from {$from->toString()}\n";   // ping from 127.0.0.1:38422

$server->send($from, 'pong');
[, $reply] = $client->receive();
echo $reply, "\n";                           // pong
```

`bindUdp()` returns a `Raphp\Socket\UdpSocket`. `receive()` suspends until a datagram arrives and returns the sender's address
and the data, or `null` once the socket is closed.
