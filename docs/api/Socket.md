# `Raphp\Socket`

Generated from the code; do not edit by hand ([index](README.md)).

## Certificate

`final readonly class Raphp\Socket\Certificate`

A certificate and its private key, as PEM files (both in one file when no key file is given).

### Certificate::__construct()

```php
public function __construct(private string $certFile, ?string $keyFile = NULL, private ?string $passphrase = NULL)
```

### Certificate::getCertFile()

```php
public function getCertFile(): string
```

### Certificate::getKeyFile()

```php
public function getKeyFile(): string
```

### Certificate::getPassphrase()

```php
public function getPassphrase(): ?string
```

### Certificate::toStreamOptions()

```php
public function toStreamOptions(): array
```

- `@return` array<string, string> the stream context options for this certificate

## ClientTlsContext

`final class Raphp\Socket\ClientTlsContext`

How a client speaks TLS: the name the server's certificate must carry (sent as SNI too), the authorities it trusts,
the oldest version it accepts, and the protocols it offers by ALPN. The peer is verified unless told otherwise.
Every `with...()` returns a changed copy.

### ClientTlsContext::__construct()

```php
public function __construct(private string $peerName = '')
```

- `@param` string $peerName the name to verify; '' to use the host of the address connected to

### ClientTlsContext::withPeerName()

```php
public function withPeerName(string $peerName): Raphp\Socket\ClientTlsContext
```

### ClientTlsContext::getPeerName()

```php
public function getPeerName(): string
```

### ClientTlsContext::withoutPeerVerification()

```php
public function withoutPeerVerification(): Raphp\Socket\ClientTlsContext
```

Accepts any certificate. Only for tests and closed networks: anyone in the middle can read everything.

### ClientTlsContext::hasPeerVerification()

```php
public function hasPeerVerification(): bool
```

### ClientTlsContext::withCaFile()

```php
public function withCaFile(?string $caFile): Raphp\Socket\ClientTlsContext
```

### ClientTlsContext::getCaFile()

```php
public function getCaFile(): ?string
```

### ClientTlsContext::withCaPath()

```php
public function withCaPath(?string $caPath): Raphp\Socket\ClientTlsContext
```

### ClientTlsContext::getCaPath()

```php
public function getCaPath(): ?string
```

### ClientTlsContext::withMinimumVersion()

```php
public function withMinimumVersion(Raphp\Socket\TlsVersion $version): Raphp\Socket\ClientTlsContext
```

### ClientTlsContext::getMinimumVersion()

```php
public function getMinimumVersion(): Raphp\Socket\TlsVersion
```

### ClientTlsContext::withApplicationLayerProtocols()

```php
public function withApplicationLayerProtocols(array $protocols): Raphp\Socket\ClientTlsContext
```

- `@param` list<string> $protocols offered by ALPN, most wanted first (`h2`, `http/1.1`)

### ClientTlsContext::getApplicationLayerProtocols()

```php
public function getApplicationLayerProtocols(): array
```

- `@return` list<string>

### ClientTlsContext::withCertificate()

```php
public function withCertificate(?Raphp\Socket\Certificate $certificate): Raphp\Socket\ClientTlsContext
```

A client certificate, for servers that ask for one.

### ClientTlsContext::getCertificate()

```php
public function getCertificate(): ?Raphp\Socket\Certificate
```

### ClientTlsContext::toStreamOptions()

```php
public function toStreamOptions(): array
```

- `@return` array<string, mixed> the `ssl` stream context options

## InheritedListener

`final class Raphp\Socket\InheritedListener`

A listening socket this process inherited from the one that started it, on a descriptor (plan P10.5): every process
given the same listener accepts connections from it (the way to share a port where `SO_REUSEPORT` does not spread
the load, as on macOS).

### InheritedListener::open()

```php
public static function open(int $descriptor, ?Raphp\Socket\ServerTlsContext $tls = NULL): Raphp\Socket\ServerSocket
```

- `@throws` SocketException when the descriptor is not an inherited listening socket

## InternetAddress

`final readonly class Raphp\Socket\InternetAddress` implements `Raphp\Socket\SocketAddress`

An IPv4 or IPv6 address and a port. Its string form is `192.0.2.1:80` or `[2001:db8::1]:80`.

### InternetAddress::__construct()

```php
public function __construct(private string $address, private int $port)
```

- `@throws` \InvalidArgumentException when the address is not an IP address or the port is out of range

### InternetAddress::fromString()

```php
public static function fromString(string $address): Raphp\Socket\InternetAddress
```

Reads `192.0.2.1:80`, `[2001:db8::1]:80`, or `2001:db8::1:80` as PHP's socket functions write it.

- `@throws` \InvalidArgumentException when it is none of these

### InternetAddress::getAddress()

```php
public function getAddress(): string
```

### InternetAddress::getPort()

```php
public function getPort(): int
```

### InternetAddress::isIpv6()

```php
public function isIpv6(): bool
```

### InternetAddress::toString()

```php
public function toString(): string
```

### InternetAddress::__toString()

```php
public function __toString(): string
```

## PendingAcceptError

`final class Raphp\Socket\PendingAcceptError` extends `Error`

A second `accept()` or `receive()` while the first still waits: a programming error.

### PendingAcceptError::__construct()

```php
public function __construct(string $what = 'accept()')
```

## ResourceServerSocket

`final class Raphp\Socket\ResourceServerSocket` implements `Raphp\Socket\ServerSocket`

A listening socket over a PHP stream resource.

### ResourceServerSocket::__construct()

```php
public function __construct(
    $resource,
    private readonly ?Raphp\Socket\ServerTlsContext $tls = NULL,
    private readonly int $chunkSize = 65536,
)
```

- `@param` resource $resource a listening stream socket
- `@param` positive-int $chunkSize for the connections it accepts

### ResourceServerSocket::accept()

```php
public function accept(?Raphp\Async\Cancellation $cancellation = NULL): ?Raphp\Socket\Socket
```

### ResourceServerSocket::acceptWaiting()

```php
public function acceptWaiting(): ?Raphp\Socket\Socket
```

A connection already waiting to be accepted, without waiting for one; null when there is none (or it is closed).
Used to empty the queue before closing (F136): with `SO_REUSEPORT` the system resets the connections still
queued on a listener that closes.

### ResourceServerSocket::getResource()

```php
public function getResource()
```

- `@return` resource|null the listening socket, to hand to other processes (P10.5); null once closed

### ResourceServerSocket::getAddress()

```php
public function getAddress(): Raphp\Socket\SocketAddress
```

### ResourceServerSocket::close()

```php
public function close(): void
```

### ResourceServerSocket::isClosed()

```php
public function isClosed(): bool
```

### ResourceServerSocket::onClose()

```php
public function onClose(Closure $onClose): void
```

- `@param` Closure(): void $onClose

### ResourceServerSocket::unreference()

```php
public function unreference(): void
```

### ResourceServerSocket::reference()

```php
public function reference(): void
```

### ResourceServerSocket::__destruct()

```php
public function __destruct()
```

## ResourceSocket

`final class Raphp\Socket\ResourceSocket` implements `Raphp\Socket\Socket`, `IteratorAggregate`, `Traversable`, `Raphp\Stream\WritableStream`, `Raphp\Stream\ReadableStream`

A socket over a PHP stream resource: a readable and a writable resource stream on the same resource, and TLS through
PHP's stream crypto.

- `@implements` \IteratorAggregate<int, string>

### ResourceSocket::__construct()

```php
public function __construct(
    $resource,
    private readonly Raphp\Socket\ClientTlsContext|Raphp\Socket\ServerTlsContext|null $tls = NULL,
    int $chunkSize = \Raphp\Stream\ReadableResourceStream::DEFAULT_CHUNK_SIZE,
)
```

- `@param` resource $resource a connected stream socket
- `@param` positive-int $chunkSize

### ResourceSocket::read()

```php
public function read(?Raphp\Async\Cancellation $cancellation = NULL, ?int $limit = NULL): ?string
```

### ResourceSocket::isReadable()

```php
public function isReadable(): bool
```

### ResourceSocket::write()

```php
public function write(string $bytes): void
```

### ResourceSocket::end()

```php
public function end(): void
```

### ResourceSocket::isWritable()

```php
public function isWritable(): bool
```

### ResourceSocket::close()

```php
public function close(): void
```

### ResourceSocket::isClosed()

```php
public function isClosed(): bool
```

### ResourceSocket::onClose()

```php
public function onClose(Closure $onClose): void
```

### ResourceSocket::getLocalAddress()

```php
public function getLocalAddress(): Raphp\Socket\SocketAddress
```

### ResourceSocket::getRemoteAddress()

```php
public function getRemoteAddress(): Raphp\Socket\SocketAddress
```

### ResourceSocket::setupTls()

```php
public function setupTls(?Raphp\Async\Cancellation $cancellation = NULL): void
```

### ResourceSocket::getTlsInfo()

```php
public function getTlsInfo(): ?Raphp\Socket\TlsInfo
```

### ResourceSocket::unreference()

```php
public function unreference(): void
```

### ResourceSocket::reference()

```php
public function reference(): void
```

### ResourceSocket::getResource()

```php
public function getResource()
```

- `@return` resource|null

### ResourceSocket::getIterator()

```php
public function getIterator(): Generator
```

- `@return` \Generator<int, string, void, void>

## ResourceUdpSocket

`final class Raphp\Socket\ResourceUdpSocket` implements `Raphp\Socket\UdpSocket`

A UDP socket over a PHP stream resource.

### ResourceUdpSocket::__construct()

```php
public function __construct($resource)
```

- `@param` resource $resource a bound UDP stream socket

### ResourceUdpSocket::receive()

```php
public function receive(?Raphp\Async\Cancellation $cancellation = NULL): ?array
```

### ResourceUdpSocket::send()

```php
public function send(Raphp\Socket\SocketAddress $address, string $data): void
```

### ResourceUdpSocket::getAddress()

```php
public function getAddress(): Raphp\Socket\SocketAddress
```

### ResourceUdpSocket::close()

```php
public function close(): void
```

### ResourceUdpSocket::isClosed()

```php
public function isClosed(): bool
```

### ResourceUdpSocket::onClose()

```php
public function onClose(Closure $onClose): void
```

- `@param` Closure(): void $onClose

## ServerSocket

`interface Raphp\Socket\ServerSocket`

A listening socket: `accept()` gives the next connection, null once the listener is closed.

### ServerSocket::accept()

```php
abstract public function accept(?Raphp\Async\Cancellation $cancellation = NULL): ?Raphp\Socket\Socket
```

Waits for the next connection. With TLS, call `setupTls()` on it: the handshake is not done here, so one slow
client cannot hold the others back.

- `@throws` PendingAcceptError when another accept() is waiting

### ServerSocket::getAddress()

```php
abstract public function getAddress(): Raphp\Socket\SocketAddress
```

### ServerSocket::close()

```php
abstract public function close(): void
```

### ServerSocket::isClosed()

```php
abstract public function isClosed(): bool
```

### ServerSocket::onClose()

```php
abstract public function onClose(Closure $onClose): void
```

- `@param` Closure(): void $onClose

### ServerSocket::unreference()

```php
abstract public function unreference(): void
```

### ServerSocket::reference()

```php
abstract public function reference(): void
```

## ServerTlsContext

`final class Raphp\Socket\ServerTlsContext`

How a server speaks TLS: its certificate (one per name, chosen by SNI, with a default), the oldest version it
accepts, and the protocols it agrees to by ALPN. Every `with...()` returns a changed copy.

### ServerTlsContext::withDefaultCertificate()

```php
public function withDefaultCertificate(Raphp\Socket\Certificate $certificate): Raphp\Socket\ServerTlsContext
```

### ServerTlsContext::getDefaultCertificate()

```php
public function getDefaultCertificate(): ?Raphp\Socket\Certificate
```

### ServerTlsContext::withCertificates()

```php
public function withCertificates(array $certificates): Raphp\Socket\ServerTlsContext
```

- `@param` array<string, Certificate> $certificates by the name (SNI) a client asks for

### ServerTlsContext::getCertificates()

```php
public function getCertificates(): array
```

- `@return` array<string, Certificate>

### ServerTlsContext::withMinimumVersion()

```php
public function withMinimumVersion(Raphp\Socket\TlsVersion $version): Raphp\Socket\ServerTlsContext
```

### ServerTlsContext::getMinimumVersion()

```php
public function getMinimumVersion(): Raphp\Socket\TlsVersion
```

### ServerTlsContext::withApplicationLayerProtocols()

```php
public function withApplicationLayerProtocols(array $protocols): Raphp\Socket\ServerTlsContext
```

- `@param` list<string> $protocols agreed to by ALPN, in the server's order of preference

### ServerTlsContext::getApplicationLayerProtocols()

```php
public function getApplicationLayerProtocols(): array
```

- `@return` list<string>

### ServerTlsContext::toStreamOptions()

```php
public function toStreamOptions(): array
```

- `@return` array<string, mixed> the `ssl` stream context options

## Socket

`interface Raphp\Socket\Socket` extends `Raphp\Stream\ReadableStream`, `Raphp\Stream\WritableStream`, `Traversable`

A connected stream socket (TCP or Unix): read and write it like any stream. `end()` closes the writing side only, so
the other side sees the end while this side can still read its answer.

### Socket::read()

```php
abstract public function read(?Raphp\Async\Cancellation $cancellation = NULL, ?int $limit = NULL): ?string
```

The next chunk, at most `$limit` bytes; null at the end.

- `@throws` CancelledException when the cancellation is requested while it waits

### Socket::getLocalAddress()

```php
abstract public function getLocalAddress(): Raphp\Socket\SocketAddress
```

### Socket::getRemoteAddress()

```php
abstract public function getRemoteAddress(): Raphp\Socket\SocketAddress
```

### Socket::setupTls()

```php
abstract public function setupTls(?Raphp\Async\Cancellation $cancellation = NULL): void
```

Does the TLS handshake, with the context the socket was made with (a client connects with one, a listener gives
one to every connection it accepts). Returns at once when it is already done.

- `@throws` TlsException when the handshake fails or there is no TLS context
- `@throws` CancelledException when the cancellation is requested first

### Socket::getTlsInfo()

```php
abstract public function getTlsInfo(): ?Raphp\Socket\TlsInfo
```

What the handshake agreed on; null before it, or without TLS.

### Socket::unreference()

```php
abstract public function unreference(): void
```

Lets the event loop end while this socket still waits.

### Socket::reference()

```php
abstract public function reference(): void
```

## SocketAddress

`interface Raphp\Socket\SocketAddress` extends `Stringable`

Where a socket is: an internet address and port, or a Unix socket's path. Its string form is what `tcp://` or `unix://` take.

### SocketAddress::toString()

```php
abstract public function toString(): string
```

## SocketException

`class Raphp\Socket\SocketException` extends `Raphp\Stream\StreamException`

A socket could not be made, bound, connected or used.

## TlsException

`final class Raphp\Socket\TlsException` extends `Raphp\Socket\SocketException`

A TLS handshake failed: the other side's certificate was refused, or it does not speak TLS as asked.

## TlsInfo

`final readonly class Raphp\Socket\TlsInfo`

What a finished TLS handshake agreed on.

### TlsInfo::__construct()

```php
public function __construct(
    private string $version,
    private string $cipherName,
    private int $cipherBits,
    private ?string $applicationLayerProtocol,
)
```

### TlsInfo::fromMeta()

```php
public static function fromMeta(array $crypto): Raphp\Socket\TlsInfo
```

- `@param` array<string, mixed> $crypto the `crypto` part of `stream_get_meta_data()`

### TlsInfo::getVersion()

```php
public function getVersion(): string
```

`TLSv1.3`, `TLSv1.2`

### TlsInfo::getCipherName()

```php
public function getCipherName(): string
```

### TlsInfo::getCipherBits()

```php
public function getCipherBits(): int
```

### TlsInfo::getApplicationLayerProtocol()

```php
public function getApplicationLayerProtocol(): ?string
```

The protocol agreed by ALPN (`h2`, `http/1.1`), or null when none was.

## TlsVersion

`enum Raphp\Socket\TlsVersion`: `string`

The oldest TLS version a side accepts. 1.2 by default: older versions are broken.

Cases:

- `V1_2 = '1.2'`
- `V1_3 = '1.3'`

### TlsVersion::methods()

```php
public function methods(bool $server): int
```

The crypto methods for PHP's streams: this version and every newer one.

## UdpSocket

`interface Raphp\Socket\UdpSocket`

A bound UDP socket: datagrams in and out.

### UdpSocket::receive()

```php
abstract public function receive(?Raphp\Async\Cancellation $cancellation = NULL): ?array
```

The next datagram and who sent it; null once the socket is closed.

- `@return` array{SocketAddress, string}|null
- `@throws` PendingAcceptError when another receive() is waiting

### UdpSocket::send()

```php
abstract public function send(Raphp\Socket\SocketAddress $address, string $data): void
```

- `@throws` SocketException when the datagram cannot be sent (too large, no route)

### UdpSocket::getAddress()

```php
abstract public function getAddress(): Raphp\Socket\SocketAddress
```

### UdpSocket::close()

```php
abstract public function close(): void
```

### UdpSocket::isClosed()

```php
abstract public function isClosed(): bool
```

### UdpSocket::onClose()

```php
abstract public function onClose(Closure $onClose): void
```

- `@param` Closure(): void $onClose

## UnixAddress

`final readonly class Raphp\Socket\UnixAddress` implements `Raphp\Socket\SocketAddress`

A Unix socket's path. Its string form is the path.

### UnixAddress::__construct()

```php
public function __construct(private string $path)
```

### UnixAddress::getPath()

```php
public function getPath(): string
```

### UnixAddress::toString()

```php
public function toString(): string
```

### UnixAddress::__toString()

```php
public function __toString(): string
```
