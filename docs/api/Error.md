# `Raphp\Error`

Generated from the code; do not edit by hand ([index](README.md)).

## ApplicationException

`final class Raphp\Error\ApplicationException` extends `Raphp\Error\RpcException`

An error defined by the application, not the framework (FRAMEWORK 6.6).

Its code starts with `E_APP_` followed by capital letters, digits and underscores, and its
`data` is free-form (anything JSON can carry).

### ApplicationException::__construct()

```php
public function __construct(
    private readonly string $applicationCode,
    string $message = '',
    mixed $data = NULL,
    ?Throwable $previous = NULL,
)
```

- `@throws` InvalidArgumentException when the code is not a well-formed `E_APP_*` code

### ApplicationException::isValidCode()

```php
public static function isValidCode(string $code): bool
```

### ApplicationException::wireCode()

```php
public function wireCode(): string
```

## ErrorCode

`enum Raphp\Error\ErrorCode`: `string`

The framework's error codes as they appear on the wire (FRAMEWORK 6.6).

The values are the exact strings sent in an IPC `error` object. Application errors use
their own `E_APP_*` codes and are not part of this enum (see `ApplicationException`).

Cases:

- `MethodNotFound = 'E_METHOD_NOT_FOUND'`
- `InvalidParams = 'E_INVALID_PARAMS'`
- `Cancelled = 'E_CANCELLED'`
- `Timeout = 'E_TIMEOUT'`
- `WorkerCrashed = 'E_WORKER_CRASHED'`
- `WorkerUnavailable = 'E_WORKER_UNAVAILABLE'`
- `PayloadTooLarge = 'E_PAYLOAD_TOO_LARGE'`
- `Protocol = 'E_PROTOCOL'`
- `Internal = 'E_INTERNAL'`

### ErrorCode::fromWire()

```php
public static function fromWire(string $code): ?Raphp\Error\ErrorCode
```

Looks a code up by its wire string. The match is exact and case-sensitive. Returns null
for anything that is not a framework code, including application codes.

## InternalErrorException

`final class Raphp\Error\InternalErrorException` extends `Raphp\Error\RpcException`

An unexpected failure inside the framework or a handler (`E_INTERNAL`).

### InternalErrorException::wireCode()

```php
public function wireCode(): string
```

## InvalidParamsException

`final class Raphp\Error\InvalidParamsException` extends `Raphp\Error\RpcException`

The parameters of a call are not valid for the method (`E_INVALID_PARAMS`).

### InvalidParamsException::wireCode()

```php
public function wireCode(): string
```

## MethodNotFoundException

`final class Raphp\Error\MethodNotFoundException` extends `Raphp\Error\RpcException`

The called method is not registered on the receiving side (`E_METHOD_NOT_FOUND`).

### MethodNotFoundException::wireCode()

```php
public function wireCode(): string
```

## PayloadTooLargeException

`final class Raphp\Error\PayloadTooLargeException` extends `Raphp\Error\RpcException`

A message is larger than the configured limit (`E_PAYLOAD_TOO_LARGE`).

### PayloadTooLargeException::wireCode()

```php
public function wireCode(): string
```

## ProtocolException

`final class Raphp\Error\ProtocolException` extends `Raphp\Error\RpcException`

A message broke the protocol: malformed, unknown kind, or wrong version (`E_PROTOCOL`).

### ProtocolException::wireCode()

```php
public function wireCode(): string
```

## RaphpException

`abstract class Raphp\Error\RaphpException` extends `RuntimeException`

The base of every exception the framework throws on purpose, so callers can catch them all
with one type.

It is abstract: throw a specific subclass. IPC errors live in this namespace and extend
`RpcException`; a module's own exceptions live in the module's namespace and extend
this class (for example `Raphp\Core\Config\InvalidConfigException`).

## RequestCancelledException

`final class Raphp\Error\RequestCancelledException` extends `Raphp\Error\RpcException`

The call was cancelled and its handler stopped (`E_CANCELLED`). Not Amp's own cancellation exception, which the RPC layer converts.

### RequestCancelledException::wireCode()

```php
public function wireCode(): string
```

## RequestTimeoutException

`final class Raphp\Error\RequestTimeoutException` extends `Raphp\Error\RpcException`

The call did not finish in time (`E_TIMEOUT`).

### RequestTimeoutException::wireCode()

```php
public function wireCode(): string
```

## RpcException

`abstract class Raphp\Error\RpcException` extends `Raphp\Error\RaphpException`

An error that travels between processes as the `error` object of a response (FRAMEWORK 6.4).

Every subclass has a fixed wire code. PHP's own `getCode()` must return an int, so the
string code is exposed as `self::wireCode()`.

On the wire an error is `{"code": string, "message": string, "data": any}`.
`self::toWire()` produces it and `self::fromWire()` reads it back into the right
subclass. The stack trace and the previous exception do not cross the wire.

Constants:

- `MAX_PEER_MESSAGE_BYTES = 2048`: The most of a peer's error message that is kept. The message ends up in logs and exception traces, and a peer could send megabytes.

### RpcException::__construct()

```php
public function __construct(string $message = '', public readonly mixed $data = NULL, ?Throwable $previous = NULL)
```

### RpcException::wireCode()

```php
abstract public function wireCode(): string
```

The code as it appears on the wire.

### RpcException::toWire()

```php
public function toWire(): array
```

- `@return` array{code: string, message: string, data: mixed}

### RpcException::fromWire()

```php
public static function fromWire(array $error): Raphp\Error\RpcException
```

Rebuilds the exception from a received `error` object.

- a framework code gives its own subclass;
- a well-formed `E_APP_*` code gives an `ApplicationException`;
- any other code (a newer peer, say) gives an `InternalErrorException` whose `data`
  keeps the original code and data, and whose message does not echo the code;
- a malformed object (no string `code` or `message`) gives a `ProtocolException`.

Extra keys are ignored, so a newer peer can add fields.

- `@param` array<array-key, mixed> $error

## Text

`final class Raphp\Error\Text`

Helpers for text that came from another process or goes into a message another process reads.

### Text::truncate()

```php
public static function truncate(string $text, int $maxBytes): string
```

Cuts text to at most `$maxBytes` bytes, never in the middle of a UTF-8 character, and marks
the cut with `...` (which is counted in the limit). Text that already fits is returned as is.

- `@param` positive-int $maxBytes at least 4

## WorkerCrashedException

`final class Raphp\Error\WorkerCrashedException` extends `Raphp\Error\RpcException`

The worker died while the call was in flight (`E_WORKER_CRASHED`). The call may or may not have run.

### WorkerCrashedException::wireCode()

```php
public function wireCode(): string
```

## WorkerUnavailableException

`final class Raphp\Error\WorkerUnavailableException` extends `Raphp\Error\RpcException`

No worker can take the call now: not ready, or its queue is full (`E_WORKER_UNAVAILABLE`).

### WorkerUnavailableException::wireCode()

```php
public function wireCode(): string
```
