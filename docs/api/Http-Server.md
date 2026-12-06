# `Raphp\Http\Server`

Generated from the code; do not edit by hand ([index](README.md)).

## Client

`final readonly class Raphp\Http\Server\Client`

The connection a request came on: its addresses, its TLS, and an id unique in this process.

### Client::__construct()

```php
public function __construct(
    private int $id,
    private Raphp\Socket\SocketAddress $remoteAddress,
    private Raphp\Socket\SocketAddress $localAddress,
    private ?Raphp\Socket\TlsInfo $tlsInfo = NULL,
)
```

### Client::getId()

```php
public function getId(): int
```

### Client::getRemoteAddress()

```php
public function getRemoteAddress(): Raphp\Socket\SocketAddress
```

### Client::getLocalAddress()

```php
public function getLocalAddress(): Raphp\Socket\SocketAddress
```

### Client::getTlsInfo()

```php
public function getTlsInfo(): ?Raphp\Socket\TlsInfo
```

What TLS agreed on; null for a connection in the clear.

## ClientException

`final class Raphp\Http\Server\ClientException` extends `Raphp\Stream\StreamException`

The client did something the server will not take: a body over its limit, a malformed chunk, or it went away while
its body was read. The server answers it (a 413, a 400) or drops the connection; a handler need not catch it.

### ClientException::__construct()

```php
public function __construct(
    private readonly Raphp\Http\Server\Client $client,
    string $message,
    private readonly int $status = 400,
    ?Throwable $previous = NULL,
)
```

### ClientException::getClient()

```php
public function getClient(): Raphp\Http\Server\Client
```

### ClientException::getStatus()

```php
public function getStatus(): int
```

The status to answer with, when an answer can still be sent.

## ClosureRequestHandler

`final readonly class Raphp\Http\Server\ClosureRequestHandler` implements `Raphp\Http\Server\RequestHandler`

A closure as a request handler.

### ClosureRequestHandler::__construct()

```php
public function __construct(private Closure $closure)
```

- `@param` Closure(Request): Response $closure

### ClosureRequestHandler::handleRequest()

```php
public function handleRequest(Raphp\Http\Server\Request $request): Raphp\Http\Server\Response
```

## HttpErrorException

`class Raphp\Http\Server\HttpErrorException` extends `Exception`

Thrown by a handler to answer with an error status: the server's error page for it is sent.

### HttpErrorException::__construct()

```php
public function __construct(
    private readonly int $status,
    private readonly ?string $reason = NULL,
    ?Throwable $previous = NULL,
    array $headers = [],
)
```

- `@param` array<string, string> $headers headers for the answer, such as `retry-after` for a 429 or `allow` for a 405 (names in any case)

### HttpErrorException::getStatus()

```php
public function getStatus(): int
```

### HttpErrorException::getReason()

```php
public function getReason(): ?string
```

### HttpErrorException::getHeaders()

```php
public function getHeaders(): array
```

- `@return` array<non-empty-string, string> the answer's headers, by lower-case name

## Message

`abstract class Raphp\Http\Server\Message`

The headers of a request or a response. Names are case-insensitive (`getHeaders()` gives them in lowercase); a name
may have several values, kept in order. A name must be an HTTP token, and a value may not hold CR, LF or NUL: what
would split one header into two (header injection) is refused when it is set, not when it is sent.

### Message::getHeaders()

```php
public function getHeaders(): array
```

- `@return` array<string, list<string>> lowercase name => values

### Message::getHeaderArray()

```php
public function getHeaderArray(string $name): array
```

- `@return` list<string> every value of the header, in order; none when it is missing

### Message::getHeader()

```php
public function getHeader(string $name): ?string
```

The header's first value; null when it is missing.

### Message::hasHeader()

```php
public function hasHeader(string $name): bool
```

### Message::setHeader()

```php
public function setHeader(string $name, array|string $value): void
```

Replaces the header's values.

- `@param` string|list<string> $value
- `@throws` \InvalidArgumentException when the name or a value is not valid in a header

### Message::addHeader()

```php
public function addHeader(string $name, array|string $value): void
```

Adds values to the header's.

- `@param` string|list<string> $value
- `@throws` \InvalidArgumentException when the name or a value is not valid in a header

### Message::removeHeader()

```php
public function removeHeader(string $name): void
```

### Message::setHeaders()

```php
public function setHeaders(array $headers): void
```

Replaces every header.

- `@param` array<string, string|list<string>> $headers
- `@throws` \InvalidArgumentException when a name or a value is not valid in a header

## Middleware

`interface Raphp\Http\Server\Middleware`

Wraps a handler: it may change the request, answer itself, or change the response the handler gives.

### Middleware::handleRequest()

```php
abstract public function handleRequest(Raphp\Http\Server\Request $request, Raphp\Http\Server\RequestHandler $requestHandler): Raphp\Http\Server\Response
```

## MissingAttributeError

`final class Raphp\Http\Server\MissingAttributeError` extends `Error`

A request attribute was read that no middleware set: a programming error.

## Request

`final class Raphp\Http\Server\Request` extends `Raphp\Http\Server\Message`

A request as the server received it: method, URI, protocol, headers, the body as it arrives, and the connection it
came on. Attributes carry what middleware learns about the request (the route's parameters, the session, the user)
to the handler.

### Request::__construct()

```php
public function __construct(
    private readonly Raphp\Http\Server\Client $client,
    private string $method,
    private Psr\Http\Message\UriInterface $uri,
    array $headers = [],
    Raphp\Http\Server\RequestBody|Raphp\Stream\ReadableStream|string $body = '',
    private string $protocol = '1.1',
)
```

- `@param` array<string, string|list<string>> $headers
- `@throws` \InvalidArgumentException when the method is not a token or a header is not valid

### Request::getClient()

```php
public function getClient(): Raphp\Http\Server\Client
```

### Request::getMethod()

```php
public function getMethod(): string
```

### Request::setMethod()

```php
public function setMethod(string $method): void
```

### Request::getUri()

```php
public function getUri(): Psr\Http\Message\UriInterface
```

### Request::setUri()

```php
public function setUri(Psr\Http\Message\UriInterface $uri): void
```

### Request::getProtocolVersion()

```php
public function getProtocolVersion(): string
```

`1.0` or `1.1`

### Request::setProtocolVersion()

```php
public function setProtocolVersion(string $protocol): void
```

### Request::getBody()

```php
public function getBody(): Raphp\Http\Server\RequestBody
```

### Request::setBody()

```php
public function setBody(Raphp\Http\Server\RequestBody|Raphp\Stream\ReadableStream|string $body): void
```

### Request::getQueryParameter()

```php
public function getQueryParameter(string $name): ?string
```

A query parameter's first value; null when it is missing.

### Request::getQueryParameterArray()

```php
public function getQueryParameterArray(string $name): array
```

- `@return` list<string> every value of the query parameter, in order

### Request::getQueryParameters()

```php
public function getQueryParameters(): array
```

- `@return` array<string, list<string>> the query's parameters, each with its values in order (`a=1&a=2`)

### Request::getCookie()

```php
public function getCookie(string $name): ?Raphp\Http\Cookie\RequestCookie
```

A cookie as the client sent it (`->getValue()`); null when it is missing.

### Request::getCookies()

```php
public function getCookies(): array
```

- `@return` array<string, RequestCookie> the cookies the client sent, the first of each name (malformed ones left out)

### Request::hasAttribute()

```php
public function hasAttribute(string $name): bool
```

### Request::getAttribute()

```php
public function getAttribute(string $name): mixed
```

- `@throws` MissingAttributeError when the attribute was never set

### Request::getAttributes()

```php
public function getAttributes(): array
```

- `@return` array<string, mixed>

### Request::setAttribute()

```php
public function setAttribute(string $name, mixed $value): void
```

### Request::removeAttribute()

```php
public function removeAttribute(string $name): void
```

## RequestBody

`final class Raphp\Http\Server\RequestBody` implements `Raphp\Stream\ReadableStream`, `IteratorAggregate`, `Traversable`

The body of a request, read as it arrives. The server stops it at the size limit (a `ClientException` from
`read()`); `increaseSizeLimit()` raises the limit for this request, for a handler that expects a large upload.

- `@implements` \IteratorAggregate<int, string>

### RequestBody::__construct()

```php
public function __construct(
    Raphp\Stream\ReadableStream|string $stream = '',
    private readonly ?Closure $upgradeSize = NULL,
)
```

- `@param` ?Closure(int): void $upgradeSize raises the limit (given by the server)

### RequestBody::read()

```php
public function read(?Raphp\Async\Cancellation $cancellation = NULL): ?string
```

### RequestBody::buffer()

```php
public function buffer(?Raphp\Async\Cancellation $cancellation = NULL, int $limit = Raphp\Http\Server\PHP_INT_MAX): string
```

Reads the whole body.

- `@throws` \Raphp\Stream\BufferException when it is longer than `$limit`
- `@throws` ClientException when it is longer than the server's limit, or the client went away

### RequestBody::isReadable()

```php
public function isReadable(): bool
```

### RequestBody::close()

```php
public function close(): void
```

### RequestBody::isClosed()

```php
public function isClosed(): bool
```

### RequestBody::onClose()

```php
public function onClose(Closure $onClose): void
```

### RequestBody::increaseSizeLimit()

```php
public function increaseSizeLimit(int $size): void
```

Raises the size limit of this request's body to at least `$size` bytes.

### RequestBody::getIterator()

```php
public function getIterator(): Generator
```

- `@return` \Generator<int, string, void, void>

## RequestHandler

`interface Raphp\Http\Server\RequestHandler`

Answers a request.

### RequestHandler::handleRequest()

```php
abstract public function handleRequest(Raphp\Http\Server\Request $request): Raphp\Http\Server\Response
```

## Response

`final class Raphp\Http\Server\Response` extends `Raphp\Http\Server\Message`

A response: status, headers, cookies, and a body given whole or as a stream. A handler that takes the connection
over (WebSocket) calls `upgrade()`: once the 101 is sent, the server gives it the socket.

### Response::__construct()

```php
public function __construct(
    private int $status = 200,
    array $headers = [],
    Raphp\Stream\ReadableStream|string $body = '',
)
```

- `@param` array<string, string|list<string>> $headers
- `@throws` \InvalidArgumentException when the status is not 100 to 599 or a header is not valid

### Response::getStatus()

```php
public function getStatus(): int
```

### Response::getReason()

```php
public function getReason(): string
```

The reason phrase sent after the status: the standard one unless set.

### Response::setStatus()

```php
public function setStatus(int $status, ?string $reason = NULL): void
```

### Response::getBody()

```php
public function getBody(): Raphp\Stream\ReadableStream
```

### Response::setBody()

```php
public function setBody(Raphp\Stream\ReadableStream|string $body): void
```

### Response::getCookies()

```php
public function getCookies(): array
```

- `@return` array<string, ResponseCookie>

### Response::getCookie()

```php
public function getCookie(string $name): ?Raphp\Http\Cookie\ResponseCookie
```

### Response::setCookie()

```php
public function setCookie(Raphp\Http\Cookie\ResponseCookie $cookie): void
```

### Response::removeCookie()

```php
public function removeCookie(string $name): void
```

### Response::upgrade()

```php
public function upgrade(Closure $upgrade): void
```

Takes the connection over after this response: the status becomes 101, and once it is sent the closure gets the
socket (the protocol switched to is the closure's to speak).

- `@param` Closure(Socket, Request, Response): void $upgrade

### Response::getUpgradeHandler()

```php
public function getUpgradeHandler(): ?Closure
```

- `@return` ?Closure(Socket, Request, Response): void

## Server

`final class Raphp\Http\Server\Server`

Raphp's HTTP/1.1 server (plan P10.4): listens on its addresses, plain or TLS, and answers each request with the
handler. Limits from `ServerLimits`: the size of a request's head and body, the stream and idle timeouts, the
connections at once (overall and per IP: the ones over are closed at once), and the requests handled at once (the
ones over wait their turn).

### Server::__construct()

```php
public function __construct(
    private readonly Psr\Log\LoggerInterface $logger,
    private readonly Raphp\Http\ServerLimits $limits = new \Raphp\Http\ServerLimits(),
    private readonly Raphp\Network\Network $network = new \Raphp\Network\SocketNetwork(),
    private readonly bool $limitLoopback = false,
)
```

- `@param` bool $limitLoopback whether connections from this machine count against `connectionsPerIp` too (they do not by default: a local proxy or load test makes many)

### Server::expose()

```php
public function expose(string $address, ?Raphp\Socket\ServerTlsContext $tls = NULL, bool $reusePort = false): void
```

Adds an address to listen on (`tcp://host:port`, `unix:///path`), with TLS if a context is given. With
`$reusePort`, other processes may listen on the same address and the system spreads connections (P10.5).

### Server::adopt()

```php
public function adopt(Raphp\Socket\ServerSocket $listener, bool $tls = false): void
```

Adds a listener made elsewhere (one inherited from the master, `\Raphp\Socket\InheritedListener`); `$tls`
says whether it was made with a TLS context, so its connections get their handshake.

### Server::start()

```php
public function start(Raphp\Http\Server\RequestHandler $handler, ?Closure $errorPage = NULL): void
```

Starts listening and answering.

- `@param` ?Closure(int, ?string): Response $errorPage the response for an error status (a plain page by default)
- `@throws` \Raphp\Network\NetworkException when an address cannot be listened on (none is then)

### Server::getAddresses()

```php
public function getAddresses(): array
```

- `@return` list<SocketAddress> the addresses listened on (with the port the system chose for `:0`)

### Server::stop()

```php
public function stop(float $grace = 3.0): void
```

Stops: no new connection; idle ones are closed at once, the requests in progress get up to `$grace` seconds to
be answered. The connections already made (waiting to be accepted, or accepted with no request yet) are served
one request if it comes within a second (F136: a reload dropped them).

### Server::errorPage()

```php
public static function errorPage(int $status, ?string $reason): Raphp\Http\Server\Response
```

A plain page for an error status.

## Status

`final class Raphp\Http\Server\Status`

The standard reason phrases (RFC 9110 and the registry).

### Status::reason()

```php
public static function reason(int $status): string
```
