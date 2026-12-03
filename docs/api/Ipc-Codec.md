# `Raphp\Ipc\Codec`

Generated from the code; do not edit by hand ([index](README.md)).

## Codec

`interface Raphp\Ipc\Codec\Codec`

Turns messages into bytes and back (FRAMEWORK 6.3). The wire format is behind this interface
so another one, such as MessagePack, can replace JSON lines later.

### Codec::encode()

```php
abstract public function encode(array $message): string
```

Encodes one message as one line, ending in a newline.

- `@param` array<array-key, mixed> $message
- `@throws` ProtocolException when the message cannot be encoded (invalid UTF-8, NaN)
- `@throws` PayloadTooLargeException when the line would be longer than the limit

### Codec::createDecoder()

```php
abstract public function createDecoder(): Raphp\Ipc\Codec\Decoder
```

Creates the decoder for one connection. A decoder holds the connection's partial input, so
connections must not share one.

## Decoder

`interface Raphp\Ipc\Codec\Decoder`

The incremental reading side of a connection: bytes go in as they arrive, whole messages come
out in order.

Usage:

    $decoder->feed($bytes);
    while (($item = $decoder->next()) !== null) {
        // a message (array) or a problem (RpcException), in the order they arrived
    }

A problem with one line (bad JSON, not an object) is returned in order and the decoder goes on
with the next line, so valid messages around it are never lost. An oversize line is different:
there is no safe way to find the next message, so the decoder reports it once and then
`self::isDead()` is true and it discards all further input.

### Decoder::feed()

```php
abstract public function feed(string $bytes): void
```

Adds received bytes. Never throws.

### Decoder::next()

```php
abstract public function next(): Raphp\Error\RpcException|array|null
```

Returns the next complete item, or null when more input is needed.

- `@return` array<array-key, mixed>|RpcException|null

### Decoder::finish()

```php
abstract public function finish(): ?Raphp\Error\RpcException
```

Call once at end of input. Returns a problem if the input stopped in the middle of a
message, or null if it ended cleanly.

### Decoder::isDead()

```php
abstract public function isDead(): bool
```

True after an oversize line: the decoder has stopped and ignores further input.

## JsonLineCodec

`final readonly class Raphp\Ipc\Codec\JsonLineCodec` implements `Raphp\Ipc\Codec\Codec`

NDJSON: one compact JSON object per line, UTF-8, each line ending in "\n" (FRAMEWORK 6.3).

Encoding never pretty-prints, so a message never contains a raw newline: JSON escapes the
newlines inside strings. Slashes stay readable and non-ASCII characters are written as
\uXXXX escapes, so every line is plain ASCII.

A line may be at most `$maxLineBytes` long, not counting the newline (default 8 MiB), nested at most
`$maxDepth` levels (default 64) and hold at most `$maxContainers` arrays and objects together
(default 200,000). The last one bounds memory: a short line of tiny arrays decodes to some 60
times its size in PHP. The three limits are checked when encoding and when decoding, so this codec
never writes a message its own decoder would refuse. The container count is the number of `[`
and `{` characters, which also counts the ones inside strings.

Constants:

- `DEFAULT_MAX_LINE_BYTES = 8388608`
- `DEFAULT_MAX_DEPTH = 64`
- `DEFAULT_MAX_CONTAINERS = 200000`

### JsonLineCodec::__construct()

```php
public function __construct(
    int $maxLineBytes = self::DEFAULT_MAX_LINE_BYTES,
    int $maxDepth = self::DEFAULT_MAX_DEPTH,
    int $maxContainers = self::DEFAULT_MAX_CONTAINERS,
)
```

- `@throws` InvalidArgumentException when a limit is not positive

### JsonLineCodec::encode()

```php
public function encode(array $message): string
```

### JsonLineCodec::createDecoder()

```php
public function createDecoder(): Raphp\Ipc\Codec\Decoder
```
