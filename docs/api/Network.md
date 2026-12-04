# `Raphp\Network`

Generated from the code; do not edit by hand ([index](README.md)).

## Dns

`final class Raphp\Network\Dns`

Name resolution that never blocks the loop (plan P8.1; Raphp's own resolver since P10.3c, `Resolver`): the hosts
file first, then the nameservers of the system (`resolv.conf`, or Windows' adapters) over UDP and TCP, answers
cached by their TTL. With no usable configuration it asks 127.0.0.1:53, as the C library does, never a blocking
lookup (F87).

`self::resolver()` is the one resolver of the current event loop, shared so its cache is. `self::install()`
also makes it the one Amp's connections use (`Amp\Dns\dnsResolver()`): the HTTP client and the WebSocket connector,
until they are replaced (P10.7, P10.9). Each of those installs it when it is made, so an Amp resolver of your own
goes in after them, and stays.

### Dns::install()

```php
public static function install(): void
```

Makes Raphp's resolver Amp's too, once per event loop.

### Dns::resolver()

```php
public static function resolver(): Raphp\Dns\Resolver
```

The resolver of the current event loop, with the system's configuration.

## Network

`interface Raphp\Network\Network`

Network services (plan P7.1, FRAMEWORK 4.2 tier 2): stream connections and listeners over TCP and Unix sockets,
and UDP. The sockets are Raphp's (`Raphp\Socket`, plan P10.3b): readable and writable streams that suspend the calling
Fiber, never the loop.

Addresses are URIs: `tcp://host:port`, `unix:///path/to.sock` and, for datagrams, `udp://host:port`. Host names are
resolved without blocking (`Dns`). TLS (P8.1): see `Tls` for the contexts.

### Network::connect()

```php
abstract public function connect(
    string $uri,
    float $timeout = 10.0,
    ?Raphp\Async\Cancellation $cancellation = NULL,
    ?Raphp\Socket\ClientTlsContext $tls = NULL,
): Raphp\Socket\Socket
```

Opens a stream connection; with `$tls`, a TLS one, handshake done, the peer verified. The name verified is the
host of a `tcp://` address unless the context names one (a `unix://` address needs the context to name it).

- `@param` float $timeout seconds to wait for the connection, including resolving the name and the TLS handshake
- `@throws` NetworkException when the address is not valid or the connection cannot be made in time, or the TLS handshake fails (the peer not trusted, its name not matching)
- `@throws` CancelledException when `$cancellation` is cancelled first

### Network::listen()

```php
abstract public function listen(
    string $uri,
    int $backlog = 128,
    ?Raphp\Socket\ServerTlsContext $tls = NULL,
    bool $reusePort = false,
): Raphp\Socket\ServerSocket
```

Listens for stream connections. `tcp://127.0.0.1:0` takes a free port; the listener's address says which.
With `$tls`, each accepted socket is ready for TLS but not yet in it: call its `setupTls()` (with a timeout of
your choice) before reading.

With `$reusePort` (TCP only), several listeners (in several processes) may share the address, and the system
spreads the connections between them (`SO_REUSEPORT`: Linux spreads; macOS takes the option but does not spread,
so share one inherited listener there, P10.5).

- `@throws` NetworkException when the address is not valid or cannot be listened on (in use, no permission)

### Network::resolve()

```php
abstract public function resolve(string $name, float $timeout = 10.0, ?Raphp\Async\Cancellation $cancellation = NULL): array
```

Resolves a host name to its addresses, IPv4 and IPv6, without blocking the loop (`Dns`): the hosts file
first, then the nameservers. An IP address is returned as it is.

- `@param` float $timeout seconds to wait for the answer
- `@return` non-empty-list<string>
- `@throws` NetworkException when the name is not valid, has no address, or no answer came in time
- `@throws` CancelledException when `$cancellation` is cancelled first

### Network::bindUdp()

```php
abstract public function bindUdp(string $uri): Raphp\Socket\UdpSocket
```

Binds a datagram socket. `udp://127.0.0.1:0` takes a free port.

- `@throws` NetworkException when the address is not valid or cannot be bound

## NetworkException

`final class Raphp\Network\NetworkException` extends `Raphp\Error\RaphpException`

A connection, a listener or a datagram socket could not be made, or an address is not one Raphp takes. The
message names the address; the underlying error is the previous exception.

## SelfSignedCertificate

`final class Raphp\Network\SelfSignedCertificate`

Makes a self-signed certificate for local use (plan P8.1): development, tests, a service on a private network. No
`openssl` command is needed (a minimal system or the CentOS 7 container may lack one): ext-openssl, which the
standalone PHP carries, does it.

```php
$certificate = SelfSignedCertificate::create('/run/myapp/tls');
$server->expose('127.0.0.1:8443', Tls::server($certificate->getCertFile(), $certificate->getKeyFile()));
$client = new HttpClient(tls: Tls::client($certificate->getCertFile()));   // trusts exactly this certificate
```

The key is ECDSA P-256; the certificate is an end-entity one (not a CA) for TLS servers, valid from now for `$days`,
with each name as a subject alternative name (an IP address as an IP entry). A browser will warn about it, as it
should; a Raphp client trusts it only when given it as its CA file.

### SelfSignedCertificate::create()

```php
public static function create(string $directory, array $names = ['localhost', '127.0.0.1', '::1'], int $days = 30): Raphp\Socket\Certificate
```

Writes `certificate.pem` and `key.pem` (mode 0600) into `$directory`, which must exist, replacing any there.

- `@param` non-empty-list<string> $names host names (`localhost`, `app.internal`, `*.app.internal`) and IP addresses
- `@param` int $days 1 to 825
- `@throws` InvalidArgumentException when a name is not a host name or an IP address, or `$days` is out of range
- `@throws` NetworkException when the directory cannot be written, or OpenSSL fails

## SocketNetwork

`final class Raphp\Network\SocketNetwork` implements `Raphp\Network\Network`

`Network` over PHP's stream sockets (plan P10.3b; until then over amphp/socket). What it adds: addresses checked before anything is tried, one exception type that
names the address, a connect timeout by default (the TLS handshake included), and TCP_NODELAY on TCP connections and listeners (without it a small
write can wait about 40 ms for the peer's delayed ACK: F77).

Every socket it makes stays out of the workers the master starts: the spawner marks every descriptor close-on-exec
just before it starts one (D51), and a test checks it for an open listener and connection.

### SocketNetwork::__construct()

```php
public function __construct(?Raphp\Dns\Resolver $resolver = NULL)
```

- `@param` ?Resolver $resolver the one to resolve names with; the event loop's shared one by default (`Dns`)

### SocketNetwork::connect()

```php
public function connect(
    string $uri,
    float $timeout = 10.0,
    ?Raphp\Async\Cancellation $cancellation = NULL,
    ?Raphp\Socket\ClientTlsContext $tls = NULL,
): Raphp\Socket\Socket
```

### SocketNetwork::listen()

```php
public function listen(
    string $uri,
    int $backlog = 128,
    ?Raphp\Socket\ServerTlsContext $tls = NULL,
    bool $reusePort = false,
): Raphp\Socket\ServerSocket
```

### SocketNetwork::resolve()

```php
public function resolve(string $name, float $timeout = 10.0, ?Raphp\Async\Cancellation $cancellation = NULL): array
```

### SocketNetwork::bindUdp()

```php
public function bindUdp(string $uri): Raphp\Socket\UdpSocket
```

## Tls

`final class Raphp\Network\Tls`

TLS settings for Raphp's servers and clients (plan P8.1), as Amp's own contexts (O13): `ServerTlsContext` for
`\Raphp\Http\HttpServer::expose()` and `Network::listen()`, `ClientTlsContext` for the HTTP client, the
WebSocket connector and `Network::connect()`. What these add over building Amp's contexts by hand:

- a certificate and key are checked when the context is made (readable, parsed, belonging together), so a wrong path
  fails at start with a message that names the file, not later at the first handshake;
- a client trusts the system's certificate authorities wherever this Linux keeps them: the standalone PHP's OpenSSL
  looks only in `/etc/ssl/cert.pem`, which CentOS and Debian do not have (F86), so the bundle is looked for in the
  places the distributions use (`self::CA_BUNDLES`).

TLS 1.2 is the oldest version accepted, both ways (Amp's default, kept). Peer and name verification stay on: a
client that must trust a private or self-signed certificate passes that certificate (or its authority) as the CA file.

Constants:

- `CA_BUNDLES = array`: Where Linux distributions keep the bundle of trusted authorities, in the order tried (the list of Go's `crypto/x509`). `SSL_CERT_FILE`, when set, comes first.

### Tls::server()

```php
public static function server(string $certificateFile, ?string $keyFile = NULL, ?string $passphrase = NULL): Raphp\Socket\ServerTlsContext
```

A server's TLS: one certificate (with its chain, if any, after it in the same file) and its private key.

- `@param` string $certificateFile PEM; may hold the key too, when `$keyFile` is null
- `@throws` NetworkException when a file cannot be read, is not PEM, or the key does not belong to the certificate

### Tls::client()

```php
public static function client(?string $caFile = NULL): Raphp\Socket\ClientTlsContext
```

A client's TLS: the peer's certificate and name are verified against `$caFile` when given (a private authority,
or a self-signed certificate itself), otherwise against the system's authorities (`self::systemCaFile()`).
The name checked is the host of the address connected to.

- `@throws` NetworkException when `$caFile` cannot be read

### Tls::systemCaFile()

```php
public static function systemCaFile(): ?string
```

The bundle of the system's trusted authorities: `SSL_CERT_FILE` when it names a readable file, otherwise the first
readable one of `self::CA_BUNDLES`. Null when there is none: OpenSSL's own default applies, and a public
server's certificate will probably fail to verify.
