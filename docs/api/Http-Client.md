# `Raphp\Http\Client`

Generated from the code; do not edit by hand ([index](README.md)).

## ParseException

`final class Raphp\Http\Client\ParseException` extends `RuntimeException`

The server's answer broke HTTP or the client's limits (headers or body too large); the previous of the exception
the caller gets.

## Request

`final class Raphp\Http\Client\Request` extends `Raphp\Http\Server\Message`

A request for `\Raphp\Http\HttpClient` (plan P10.9; Amp's `Request` before, with the same names): a URL, a
method, headers and a body. A string body is sent with its length; a stream is sent in chunks as it is read.

```php
$request = new Request('https://example.org/items', 'POST', json_encode($item));
$request->setHeader('content-type', 'application/json');
```

### Request::__construct()

```php
public function __construct(
    Psr\Http\Message\UriInterface|string $uri,
    string $method = 'GET',
    private Raphp\Stream\ReadableStream|string $body = '',
)
```

- `@throws` InvalidArgumentException when the URL is not an absolute http:// or https:// one, or the method not a token

### Request::getUri()

```php
public function getUri(): Raphp\Http\Uri
```

### Request::setUri()

```php
public function setUri(Psr\Http\Message\UriInterface|string $uri): void
```

- `@throws` InvalidArgumentException when the URL is not an absolute http:// or https:// one

### Request::getMethod()

```php
public function getMethod(): string
```

### Request::setMethod()

```php
public function setMethod(string $method): void
```

- `@throws` InvalidArgumentException when it is not an HTTP token

### Request::getBody()

```php
public function getBody(): Raphp\Stream\ReadableStream|string
```

### Request::setBody()

```php
public function setBody(Raphp\Stream\ReadableStream|string $body): void
```

## Response

`final class Raphp\Http\Client\Response` extends `Raphp\Http\Server\Message`

A response from `\Raphp\Http\HttpClient` (plan P10.9; Amp's `Response` before, with the same names): it is
returned once the headers have arrived, and its body is read as it comes (`ResponseBody`).

### Response::getProtocolVersion()

```php
public function getProtocolVersion(): string
```

### Response::getStatus()

```php
public function getStatus(): int
```

### Response::getReason()

```php
public function getReason(): string
```

### Response::getBody()

```php
public function getBody(): Raphp\Http\Client\ResponseBody
```

### Response::getRequest()

```php
public function getRequest(): Raphp\Http\Client\Request
```

The request this answers: after redirects, the last one (its URL the one that answered).

### Response::getPreviousResponse()

```php
public function getPreviousResponse(): ?Raphp\Http\Client\Response
```

The redirect that led here, if one did (its body already read and dropped).

## ResponseBody

`final class Raphp\Http\Client\ResponseBody` implements `Raphp\Stream\ReadableStream`, `IteratorAggregate`, `Amp\Closable`, `Traversable`, `Amp\ByteStream\ReadableStream`

A response's body, read as it arrives. Reading fails with a `StreamException` when the body is over the client's
`responseBytes` (its previous a `ParseException`) or a timeout passes (its previous a `TimeoutException`).
Its connection goes back to the pool when the body has been read to its end; a body closed or dropped before that
closes its connection.

- `@implements` \IteratorAggregate<int, string>

### ResponseBody::read()

```php
public function read(?Amp\Cancellation $cancellation = NULL): ?string
```

### ResponseBody::buffer()

```php
public function buffer(?Raphp\Async\Cancellation $cancellation = NULL, int $limit = Raphp\Http\Client\PHP_INT_MAX): string
```

Reads the whole body.

- `@throws` \Raphp\Stream\BufferException when it is longer than `$limit`
- `@throws` StreamException when it is over the client's limit, a timeout passes, or the connection fails

### ResponseBody::isReadable()

```php
public function isReadable(): bool
```

### ResponseBody::close()

```php
public function close(): void
```

### ResponseBody::isClosed()

```php
public function isClosed(): bool
```

### ResponseBody::onClose()

```php
public function onClose(Closure $onClose): void
```

### ResponseBody::__destruct()

```php
public function __destruct()
```

### ResponseBody::getIterator()

```php
public function getIterator(): Generator
```

- `@return` \Generator<int, string, void, void>

## TimeoutException

`final class Raphp\Http\Client\TimeoutException` extends `RuntimeException`

A request's `transferTimeout` or `inactivityTimeout` passed; the previous of the exception the caller gets.
