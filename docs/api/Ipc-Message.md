# `Raphp\Ipc\Message`

Generated from the code; do not edit by hand ([index](README.md)).

## Bye

`final readonly class Raphp\Ipc\Message\Bye` implements `Raphp\Ipc\Message\Envelope`

Announces an orderly close: `{"kind": "bye", "reason": "shutdown"}` (FRAMEWORK 5.5).

### Bye::__construct()

```php
public function __construct(public string $reason = '')
```

- `@throws` InvalidArgumentException when the reason is longer than 256 bytes

### Bye::kind()

```php
public function kind(): Raphp\Ipc\Message\Kind
```

### Bye::toArray()

```php
public function toArray(): array
```

## Cancel

`final readonly class Raphp\Ipc\Message\Cancel` implements `Raphp\Ipc\Message\Envelope`

Asks the other side to stop the request with this id: `{"kind": "cancel", "ref": 17}`. The
request still gets its one `Response`, usually `E_CANCELLED` (FRAMEWORK 6.7).

### Cancel::__construct()

```php
public function __construct(public int $ref)
```

- `@throws` InvalidArgumentException when the ref is not positive

### Cancel::kind()

```php
public function kind(): Raphp\Ipc\Message\Kind
```

### Cancel::toArray()

```php
public function toArray(): array
```

## Envelope

`interface Raphp\Ipc\Message\Envelope`

One message of the IPC protocol: an immutable value that knows its kind and how it looks on
the wire. Build one from a decoded line with `EnvelopeReader`; hand `self::toArray()`
to a `\Raphp\Ipc\Codec\Codec` to send it.

### Envelope::kind()

```php
abstract public function kind(): Raphp\Ipc\Message\Kind
```

### Envelope::toArray()

```php
abstract public function toArray(): array
```

The message as the object that goes on the wire, keys in the documented order.

- `@return` array<string, mixed>

## EnvelopeReader

`final readonly class Raphp\Ipc\Message\EnvelopeReader`

Turns a decoded line into a typed `Envelope`, or refuses it with a `ProtocolException`
(`E_PROTOCOL`).

This class checks the *types* of the wire fields; the message classes check the *values*
(positive ids, non-empty names), and their complaints are passed on as protocol errors. Extra
keys are ignored so a newer peer can add fields. A missing required field, a field of the wrong
type (a float or a string where an integer belongs, `null` where an object belongs) and an
unknown `kind` are all refused.

### EnvelopeReader::read()

```php
public function read(array $data): Raphp\Ipc\Message\Envelope
```

- `@param` array<array-key, mixed> $data one decoded line
- `@throws` ProtocolException

## Event

`final readonly class Raphp\Ipc\Message\Event` implements `Raphp\Ipc\Message\Envelope`

A notification nothing answers. With a `ref` it belongs to the request of that id (progress,
streaming); without one it is an application event
(`{"kind": "evt", "method": "app.theme_changed", "params": {...}}`).

### Event::__construct()

```php
public function __construct(public string $method, public array $params = [], public ?int $ref = NULL)
```

- `@param` array<array-key, mixed> $params
- `@throws` InvalidArgumentException when the method is empty, the ref is not positive, or the params are a list

### Event::kind()

```php
public function kind(): Raphp\Ipc\Message\Kind
```

### Event::toArray()

```php
public function toArray(): array
```

## Hello

`final readonly class Raphp\Ipc\Message\Hello` implements `Raphp\Ipc\Message\Envelope`

The first message each side sends: protocol version, who it is and what it can do
(FRAMEWORK 6.5). The handshake itself is built in P2.7; this is only the message.

`role` is a free string for now ("worker", "master"), because attachable clients such as
inspectors may add roles. P2.7 decides which roles it accepts.

### Hello::__construct()

```php
public function __construct(
    public int $proto,
    public string $role,
    public string $name,
    public int $pid,
    public array $caps = [],
)
```

- `@param` list<string> $caps
- `@throws` InvalidArgumentException when the version or pid is not positive, or the role or name is empty

### Hello::kind()

```php
public function kind(): Raphp\Ipc\Message\Kind
```

### Hello::toArray()

```php
public function toArray(): array
```

## Kind

`enum Raphp\Ipc\Message\Kind`: `string`

The `kind` field of an envelope (FRAMEWORK 6.4). The values are the exact strings on the wire.

Cases:

- `Request = 'req'`
- `Response = 'res'`
- `Event = 'evt'`
- `Cancel = 'cancel'`
- `Hello = 'hello'`
- `Bye = 'bye'`
- `Ping = 'ping'`
- `Pong = 'pong'`

## Ping

`final readonly class Raphp\Ipc\Message\Ping` implements `Raphp\Ipc\Message\Envelope`

A liveness probe: `{"kind": "ping"}`. The other side answers with `Pong` (FRAMEWORK 6.8).

### Ping::kind()

```php
public function kind(): Raphp\Ipc\Message\Kind
```

### Ping::toArray()

```php
public function toArray(): array
```

## Pong

`final readonly class Raphp\Ipc\Message\Pong` implements `Raphp\Ipc\Message\Envelope`

The answer to a `Ping`: `{"kind": "pong"}`.

### Pong::kind()

```php
public function kind(): Raphp\Ipc\Message\Kind
```

### Pong::toArray()

```php
public function toArray(): array
```

## Request

`final readonly class Raphp\Ipc\Message\Request` implements `Raphp\Ipc\Message\Envelope`

A call: `{"id": 17, "kind": "req", "method": "files.scan", "params": {...}}`. It is answered by
zero or more `Event`s with `ref = id`, then exactly one `Response`.

The optional `trace` is an id that follows one operation across processes, so log lines on
both sides can be matched (letters, digits, `_`, `.`, `-`, at most 64 characters).

### Request::__construct()

```php
public function __construct(
    public int $id,
    public string $method,
    public array $params = [],
    public ?string $trace = NULL,
)
```

- `@param` array<array-key, mixed> $params
- `@throws` InvalidArgumentException when the id is not positive, the method is empty, the params are a list, or the trace id is not valid

### Request::kind()

```php
public function kind(): Raphp\Ipc\Message\Kind
```

### Request::toArray()

```php
public function toArray(): array
```

## Response

`final readonly class Raphp\Ipc\Message\Response` implements `Raphp\Ipc\Message\Envelope`

The one answer to a `Request`: either `{"id": 17, "kind": "res", "result": ...}` or
`{"id": 17, "kind": "res", "error": {...}}`. Build it with `self::success()` or
`self::failure()`.

### Response::success()

```php
public static function success(int $id, mixed $result = NULL): Raphp\Ipc\Message\Response
```

- `@throws` InvalidArgumentException when the id is not positive

### Response::failure()

```php
public static function failure(int $id, Raphp\Error\RpcException $error): Raphp\Ipc\Message\Response
```

- `@throws` InvalidArgumentException when the id is not positive

### Response::isFailure()

```php
public function isFailure(): bool
```

### Response::kind()

```php
public function kind(): Raphp\Ipc\Message\Kind
```

### Response::toArray()

```php
public function toArray(): array
```
