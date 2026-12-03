# `Raphp\Ipc\Transport`

Generated from the code; do not edit by hand ([index](README.md)).

## StreamTransport

`final class Raphp\Ipc\Transport\StreamTransport` implements `Raphp\Ipc\Transport\Transport`

A `Transport` over Amp byte streams, normally the two directions of one stream socket.

Closing cancels the event-loop watchers before the descriptor is released, so a read that is
waiting never meets a closed stream (finding F5). When it was built from a resource with
`self::fromResource()` it also closes that resource, so the descriptor is freed at once
and does not wait for garbage collection.

Constants:

- `DEFAULT_CHUNK_SIZE = 65536`: Bytes asked for per read. Not measured yet: P2.13 tunes it.

### StreamTransport::__construct()

```php
public function __construct(
    private readonly Amp\ByteStream\ReadableStream $input,
    private readonly Amp\ByteStream\WritableStream $output,
    private readonly mixed $resource = NULL,
)
```

- `@param` resource|null $resource a resource both streams use, closed after them when set

### StreamTransport::fromResource()

```php
public static function fromResource(mixed $resource, int $chunkSize = self::DEFAULT_CHUNK_SIZE): Raphp\Ipc\Transport\StreamTransport
```

Wraps a stream socket (for example one end of a socket pair) for reading and writing.
The transport takes over the resource: do not read, write or close it yourself afterwards.

- `@param` mixed $resource a stream resource; anything else is refused
- `@param` int $chunkSize bytes asked for per read, at least 1
- `@throws` InvalidArgumentException when it is not an open stream or the chunk size is not positive

### StreamTransport::read()

```php
public function read(?Raphp\Async\Cancellation $cancellation = NULL): ?string
```

### StreamTransport::write()

```php
public function write(string $bytes): void
```

### StreamTransport::end()

```php
public function end(): void
```

Waits for the writes that are still pending, then ends the output. Amp's own `end()` does
not wait: it fails the writes still queued, which would lose the tail of a message.

### StreamTransport::close()

```php
public function close(): void
```

### StreamTransport::isClosed()

```php
public function isClosed(): bool
```

### StreamTransport::onClose()

```php
public function onClose(Closure $onClose): void
```

- `@param` Closure(): void $onClose

## Transport

`interface Raphp\Ipc\Transport\Transport`

A two-way stream of bytes between two processes (FRAMEWORK 6.1). It knows nothing about
messages: framing is the `\Raphp\Ipc\Codec\Codec`'s job. The only MVP implementation is
`StreamTransport`; a Windows named-pipe transport can be added without touching the
protocol code.

Reading and writing are independent: one fiber may read while others write. Only one read may
be pending at a time.

Whoever owns the transport closes it. When `self::read()` returns null the peer has
finished sending, but this side may still write until it calls `self::end()` or
`self::close()`.

### Transport::read()

```php
abstract public function read(?Raphp\Async\Cancellation $cancellation = NULL): ?string
```

Waits for the next chunk of bytes. Returns null when the peer has finished sending (end of
input), and also after this transport was closed.

- `@throws` CancelledException when the cancellation is triggered while waiting
- `@throws` PendingReadError when another read is already waiting
- `@throws` StreamException when reading fails

### Transport::write()

```php
abstract public function write(string $bytes): void
```

Writes all the bytes, in order after every earlier write. When the peer reads slowly this
waits, so a fast sender cannot fill memory with data nobody has taken (back-pressure).
Several fibers may write at once; each call's bytes stay together.

- `@throws` ClosedException when this side can no longer write (ended, closed, or the peer is gone)
- `@throws` StreamException when writing fails

### Transport::end()

```php
abstract public function end(): void
```

Says that nothing more will be written. It waits for the writes that are still pending
(so none is cut short), then the peer sees end of input. A write started after this call
fails. This side can still read. To give up on pending writes instead, call
`self::close()`.

### Transport::close()

```php
abstract public function close(): void
```

Closes both directions at once and releases the descriptor. Does nothing when already closed.

### Transport::isClosed()

```php
abstract public function isClosed(): bool
```

True once both directions are finished: the peer has finished sending and this side has
ended its own writing, or `self::close()` was called.

### Transport::onClose()

```php
abstract public function onClose(Closure $onClose): void
```

Runs the callback once, when `self::isClosed()` becomes true (at once if it already is).

- `@param` Closure(): void $onClose
