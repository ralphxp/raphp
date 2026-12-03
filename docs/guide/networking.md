# Sockets, DNS and TLS

`Raphp\Network\AmpNetwork` opens TCP and Unix socket connections, listens for them, sends UDP datagrams and resolves
host names, all without blocking the event loop. For HTTP use the [HTTP client](http-client.md) or the
[HTTP server](routing.md) instead; for WebSocket see [WebSockets](websockets.md).

## Listening and connecting

```php
<?php

declare(strict_types=1);

use Raphp\Network\AmpNetwork;
use function Raphp\Async\async;

require __DIR__ . '/../../vendor/autoload.php';

$network = new AmpNetwork();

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
- The sockets are Amp's (`Amp\Socket\Socket`, `Amp\Socket\ServerSocket`). `read()` and `accept()` suspend the current
  fiber, not the loop, so handle each connection in its own fiber with `async()`, as above.
- `read()` returns `null` when the other side has closed the connection.
- TCP connections and listeners have `TCP_NODELAY` set, so small writes leave at once.
- Sockets you open in the master are never inherited by its workers.

`listen()` takes a `backlog` (default 128). It throws `NetworkException` when the address is in use or not allowed.

## Connect timeouts

[`AmpNetwork::connect()`](../api/Network.md#ampnetworkconnect) takes a `timeout` (default 10 seconds) and an optional `Cancellation`. Every failure is a
`Raphp\Network\NetworkException` that names the address.

> **Warning:** the timeout applies to **each attempt**, and Amp makes up to three attempts with pauses in between. A
> refused connection is reported after about 6 seconds, even with `timeout: 1.0`:
>
> ```
> cannot connect to "tcp://127.0.0.1:1": Connection to tcp://127.0.0.1:1 failed after 3 attempts; ... (6.00s)
> ```
>
> A cancellation does not cut this short either: the pauses between attempts (2 then 4 seconds) do not watch it, so
> with `cancellation: new Raphp\Async\TimeoutCancellation(0.5)` the same connect threw `CancelledException` after 2 seconds.
> Plan for a refused connection to take 2 to 6 seconds to report.

With TLS, the handshake gets what is left of the timeout. A server that accepts but never answers the handshake fails
with `the TLS handshake took longer than 1 s`.

## Resolving host names

```php
print_r($network->resolve('localhost', timeout: 2.0));   // ['127.0.0.1', '::1']
print_r($network->resolve('127.0.0.1'));                 // ['127.0.0.1']: an IP address comes back as it is
```

`resolve()` returns IPv4 and IPv6 addresses and never blocks the loop. It reads the hosts file first, then asks the
nameservers of `/etc/resolv.conf`, and caches answers. A name with no address, or no answer in time, throws
`NetworkException`.

Never call `gethostbyname()` in a Raphp process: it blocks. Amp's own resolver silently falls back to it on a system
without `/etc/resolv.conf`; Raphp's resolver asks `127.0.0.1:53` instead. `AmpNetwork`, the HTTP client and the
WebSocket connector install Raphp's resolver for you. If you open Amp sockets directly, call
`Raphp\Network\Dns::install()` once first.

## TLS

[`Tls`](../api/Network.md#tls) makes Amp's TLS contexts: `Tls::server()` for `listen()`, `Tls::client()` for `connect()`. For
development and tests, `SelfSignedCertificate::create()` writes a certificate and key into a directory:

```php
use Raphp\Async\CancelledException;
use Amp\Socket\SocketException;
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

`bindUdp()` returns an Amp `UdpSocket`. `receive()` suspends until a datagram arrives and returns the sender's address
and the data, or `null` once the socket is closed.
