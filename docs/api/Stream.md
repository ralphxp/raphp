# `Raphp\Stream`

Generated from the code; do not edit by hand ([index](README.md)).

## BufferException

`final class Raphp\Stream\BufferException` extends `Raphp\Stream\StreamException`

`buffer()` read more than its limit; what it had read is kept.

### BufferException::__construct()

```php
public function __construct(private readonly string $buffer, string $message)
```

### BufferException::getBuffer()

```php
public function getBuffer(): string
```

What was read before the limit was passed.

## ClosedException

`class Raphp\Stream\ClosedException` extends `Raphp\Stream\StreamException`

A write to a stream that is closed, by this side or the other.

## CompressingStream

`final class Raphp\Stream\CompressingStream` implements `Raphp\Stream\ReadableStream`, `IteratorAggregate`, `Traversable`

Compresses a stream as it is read (plan P8.1), over ext-zlib: memory stays at about one source chunk and zlib's own
state (about 256 KiB), whatever the length of the stream.

```php
pipe(new CompressingStream($file), $socket);   // gzip by default
```

By default zlib decides when to emit, which compresses best; with `$flushEachChunk` every source chunk is emitted
as soon as it is read (a live feed that the reader must see at once), at some cost in size.

- `@implements` IteratorAggregate<int, string>

### CompressingStream::__construct()

```php
public function __construct(
    private readonly Raphp\Stream\ReadableStream $source,
    Raphp\Stream\CompressionFormat $format = \Raphp\Stream\CompressionFormat::Gzip,
    int $level = -1,
    private readonly bool $flushEachChunk = false,
)
```

- `@param` int $level 0 (stored) to 9 (smallest); -1 is zlib's default, 6
- `@throws` InvalidArgumentException when the level is out of range

### CompressingStream::read()

```php
public function read(?Raphp\Async\Cancellation $cancellation = NULL): ?string
```

- `@throws` CompressionException when zlib fails (not seen in practice)

### CompressingStream::isReadable()

```php
public function isReadable(): bool
```

### CompressingStream::close()

```php
public function close(): void
```

### CompressingStream::isClosed()

```php
public function isClosed(): bool
```

### CompressingStream::onClose()

```php
public function onClose(Closure $onClose): void
```

### CompressingStream::getIterator()

```php
public function getIterator(): Generator
```

- `@return` \Generator<int, string, void, void>

## CompressionException

`final class Raphp\Stream\CompressionException` extends `Raphp\Stream\StreamException`

Compressed data that cannot be taken: corrupt, cut short, followed by more data, or larger once decompressed than
the limit allows. A `StreamException`, like any other failed read, so code that handles those handles this too.

## CompressionFormat

`enum Raphp\Stream\CompressionFormat`

The framing around deflate data: gzip (files, HTTP `gzip`), zlib (HTTP `deflate`), or none (inside other formats).

Cases:

- `Gzip`
- `Zlib`
- `Raw`

### CompressionFormat::encoding()

```php
public function encoding(): int
```

The zlib extension's encoding constant.

## DecompressingStream

`final class Raphp\Stream\DecompressingStream` implements `Raphp\Stream\ReadableStream`, `IteratorAggregate`, `Traversable`

Decompresses a stream as it is read (plan P8.1), over ext-zlib, safe for data from anyone:

- **bounded memory**: the input goes to zlib in slices of 1 KiB, so one read gives at most about 1 MiB, however
  well the data compresses (deflate reaches about 1,000 to 1; Amp's own stream inflates a whole source chunk at once:
  65 KB became 64 MiB in one read, F88);
- **a limit on the total**: past `$maxBytes` of output the read fails, so a small "bomb" cannot fill the disk or
  memory of whatever consumes the stream;
- **only whole, single streams**: data cut short (no end marker), corrupt data, or anything after the end is an
  error, where Amp's stream returns what it got and reports a clean end (F88). Concatenated gzip members
  (`cat a.gz b.gz`) are taken as data after the end.

Every failure is a `CompressionException` and closes the stream.

- `@implements` IteratorAggregate<int, string>

### DecompressingStream::__construct()

```php
public function __construct(
    private readonly Raphp\Stream\ReadableStream $source,
    private readonly int $maxBytes,
    Raphp\Stream\CompressionFormat $format = \Raphp\Stream\CompressionFormat::Gzip,
)
```

- `@param` int $maxBytes the most output taken; at least 1
- `@throws` InvalidArgumentException when the limit is below 1

### DecompressingStream::read()

```php
public function read(?Raphp\Async\Cancellation $cancellation = NULL): ?string
```

- `@throws` CompressionException

### DecompressingStream::isReadable()

```php
public function isReadable(): bool
```

### DecompressingStream::close()

```php
public function close(): void
```

### DecompressingStream::isClosed()

```php
public function isClosed(): bool
```

### DecompressingStream::onClose()

```php
public function onClose(Closure $onClose): void
```

### DecompressingStream::getIterator()

```php
public function getIterator(): Generator
```

- `@return` \Generator<int, string, void, void>

## LineBuffer

`final class Raphp\Stream\LineBuffer`

Cuts incoming chunks of bytes into lines, for callers that are handed chunks (the output callback of
`\Raphp\Process\ProcessRunner`, a socket's data event). For a stream that can be read, use
`LineReader`.

A line ends at "\n"; one "\r" just before it is dropped too, so "\r\n" works. Other "\r" stay.
Empty lines are lines. The bytes are not interpreted: nothing here assumes UTF-8.

Unlike `Raphp\Stream\splitLines()` it has a limit: a source that never sends a newline cannot make
it grow without bound (finding F54). A line longer than `$maxLineBytes` (not counting the line
ending) raises `LineTooLongException` and the buffer is emptied. Each chunk is scanned once,
so a very long line arriving in small chunks costs time in proportion to its length, not its square.

Constants:

- `DEFAULT_MAX_LINE_BYTES = 1048576`: The longest line accepted by default (my number, unmeasured).

### LineBuffer::__construct()

```php
public function __construct(private readonly int $maxLineBytes = self::DEFAULT_MAX_LINE_BYTES)
```

- `@param` int $maxLineBytes the longest line allowed, at least 1
- `@throws` InvalidArgumentException when the limit is below 1

### LineBuffer::feed()

```php
public function feed(string $chunk): array
```

Adds a chunk and returns the lines it completed, in order, without their line endings.

- `@return` list<string>
- `@throws` LineTooLongException when a line is longer than the limit

### LineBuffer::finish()

```php
public function finish(): ?string
```

The last line, when the input ended without a final newline, or null when there is nothing left.
The buffer is empty afterwards.

- `@throws` LineTooLongException when that last line is longer than the limit

### LineBuffer::pendingBytes()

```php
public function pendingBytes(): int
```

How many bytes of an unfinished line are held.

## LineReader

`final readonly class Raphp\Stream\LineReader`

Reads a stream line by line, with a limit on the length of a line (see `LineBuffer`).

Reading a stream to the end consumes it; stopping early leaves the stream open, and closing it is the
caller's job.

### LineReader::__construct()

```php
public function __construct(private int $maxLineBytes = \Raphp\Stream\LineBuffer::DEFAULT_MAX_LINE_BYTES)
```

- `@param` int $maxLineBytes the longest line allowed, at least 1
- `@throws` InvalidArgumentException when the limit is below 1

### LineReader::lines()

```php
public function lines(Raphp\Stream\ReadableStream $stream, ?Raphp\Async\Cancellation $cancellation = NULL): Generator
```

The lines of the stream, one at a time, as they arrive. A last line without a newline is delivered
too; an input that ends with a newline has no extra empty line.

- `@return` Generator<int, string>
- `@throws` LineTooLongException when a line is longer than the limit
- `@throws` CancelledException

## LineTooLongException

`final class Raphp\Stream\LineTooLongException` extends `RuntimeException`

A line is longer than the limit. The line is not delivered, and the reader or buffer that raised
this is finished.

## PendingReadError

`final class Raphp\Stream\PendingReadError` extends `Error`

A second `read()` while the first is still waiting: a stream has one reader at a time. A programming error.

### PendingReadError::__construct()

```php
public function __construct()
```

## ProgressStream

`final class Raphp\Stream\ProgressStream` implements `Raphp\Stream\ReadableStream`, `IteratorAggregate`, `Traversable`

A stream that tells how far it has been read: wrap a source, pass it to `Raphp\Stream\pipe()` or
read it yourself, and report to a progress callback, for example a worker's
`\Raphp\Rpc\ProgressReporter` (FRAMEWORK 6.4).

Reports are throttled to one per `$minInterval` seconds, so a fast stream does not flood the
connection with progress events; the end of the stream is always reported, so the last report
is exact. The callback runs inside `read()`: a callback that throws makes `read()` throw.

- `@implements` IteratorAggregate<int, string>

### ProgressStream::__construct()

```php
public function __construct(
    private readonly Raphp\Stream\ReadableStream $source,
    private readonly Closure $onProgress,
    private readonly ?int $total = NULL,
    private readonly float $minInterval = 0.1,
)
```

- `@param` Closure(int, int|null): void $onProgress called with the bytes read so far and the total, when it is known
- `@param` int|null $total the size of the source, when known (a file's size), only passed along
- `@param` float $minInterval seconds between two reports; 0 reports after every chunk
- `@throws` InvalidArgumentException when the interval is negative or the total is negative

### ProgressStream::read()

```php
public function read(?Raphp\Async\Cancellation $cancellation = NULL): ?string
```

### ProgressStream::bytesRead()

```php
public function bytesRead(): int
```

The bytes read so far.

### ProgressStream::isReadable()

```php
public function isReadable(): bool
```

### ProgressStream::close()

```php
public function close(): void
```

### ProgressStream::isClosed()

```php
public function isClosed(): bool
```

### ProgressStream::onClose()

```php
public function onClose(Closure $onClose): void
```

### ProgressStream::getIterator()

```php
public function getIterator(): Generator
```

- `@return` \Generator<int, string, void, void>

## ReadableBuffer

`final class Raphp\Stream\ReadableBuffer` implements `Raphp\Stream\ReadableStream`, `IteratorAggregate`, `Traversable`

A string as a readable stream: one chunk, then the end (none if the string is empty).

- `@implements` \IteratorAggregate<int, string>

### ReadableBuffer::__construct()

```php
public function __construct(string $contents = '')
```

### ReadableBuffer::read()

```php
public function read(?Raphp\Async\Cancellation $cancellation = NULL): ?string
```

### ReadableBuffer::isReadable()

```php
public function isReadable(): bool
```

### ReadableBuffer::close()

```php
public function close(): void
```

### ReadableBuffer::isClosed()

```php
public function isClosed(): bool
```

### ReadableBuffer::onClose()

```php
public function onClose(Closure $onClose): void
```

### ReadableBuffer::getIterator()

```php
public function getIterator(): Generator
```

- `@return` \Generator<int, string, void, void>

## ReadableIterableStream

`final class Raphp\Stream\ReadableIterableStream` implements `Raphp\Stream\ReadableStream`, `IteratorAggregate`, `Traversable`

Chunks from an array or a generator as a readable stream. A generator may wait (for a timer, another stream) between
its chunks; it runs in its own fiber, so a cancelled `read()` returns at once and the next `read()` gets the chunk it
was waiting for. A value that is not a string fails the stream.

- `@implements` \IteratorAggregate<int, string>

### ReadableIterableStream::__construct()

```php
public function __construct(iterable $chunks)
```

- `@param` iterable<mixed, mixed> $chunks strings

### ReadableIterableStream::read()

```php
public function read(?Raphp\Async\Cancellation $cancellation = NULL): ?string
```

- `@throws` PendingReadError when another read is waiting
- `@throws` StreamException when a chunk is not a string
- `@throws` CancelledException when the cancellation is requested while it waits

### ReadableIterableStream::isReadable()

```php
public function isReadable(): bool
```

### ReadableIterableStream::close()

```php
public function close(): void
```

### ReadableIterableStream::isClosed()

```php
public function isClosed(): bool
```

### ReadableIterableStream::onClose()

```php
public function onClose(Closure $onClose): void
```

### ReadableIterableStream::getIterator()

```php
public function getIterator(): Generator
```

- `@return` \Generator<int, string, void, void>

## ReadableResourceStream

`final class Raphp\Stream\ReadableResourceStream` implements `Raphp\Stream\ReadableStream`, `IteratorAggregate`, `Traversable`

A readable PHP stream resource (a socket, a pipe, a file) read without blocking: `read()` gives what has arrived,
or waits on the event loop for it. A reader that gets chunks without ever waiting lets other work run every few
reads, so a fast source cannot starve the loop.

- `@implements` \IteratorAggregate<int, string>

Constants:

- `DEFAULT_CHUNK_SIZE = 8192`

### ReadableResourceStream::__construct()

```php
public function __construct(mixed $resource, int $chunkSize = self::DEFAULT_CHUNK_SIZE)
```

### ReadableResourceStream::read()

```php
public function read(?Raphp\Async\Cancellation $cancellation = NULL, ?int $limit = NULL): ?string
```

The next chunk, at most `$limit` bytes (the chunk size by default); null at the end.

- `@throws` PendingReadError when another read is waiting
- `@throws` CancelledException when the cancellation is requested while it waits

### ReadableResourceStream::isReadable()

```php
public function isReadable(): bool
```

### ReadableResourceStream::close()

```php
public function close(): void
```

Stops reading: a socket stops receiving (its writing side stays), another stream is closed.

### ReadableResourceStream::isClosed()

```php
public function isClosed(): bool
```

### ReadableResourceStream::onClose()

```php
public function onClose(Closure $onClose): void
```

### ReadableResourceStream::unreference()

```php
public function unreference(): void
```

Lets the event loop end while this stream still waits (a stream that should not keep the process alive).

### ReadableResourceStream::reference()

```php
public function reference(): void
```

### ReadableResourceStream::__destruct()

```php
public function __destruct()
```

### ReadableResourceStream::getIterator()

```php
public function getIterator(): Generator
```

- `@return` \Generator<int, string, void, void>

## ReadableStream

`interface Raphp\Stream\ReadableStream` extends `Traversable`

Bytes that arrive in chunks: `read()` waits for the next chunk and returns null at the end. Iterating a stream
gives its chunks.

- `@extends` \Traversable<int, string>

### ReadableStream::read()

```php
abstract public function read(?Raphp\Async\Cancellation $cancellation = NULL): ?string
```

The next chunk, waiting for it if need be; null at the end.

- `@throws` StreamException when the stream fails
- `@throws` \Raphp\Async\CancelledException when `$cancellation` comes first

### ReadableStream::isReadable()

```php
abstract public function isReadable(): bool
```

Whether more may come: false once the end was read, or the stream closed.

### ReadableStream::close()

```php
abstract public function close(): void
```

Closes the stream; a read waiting fails.

### ReadableStream::isClosed()

```php
abstract public function isClosed(): bool
```

### ReadableStream::onClose()

```php
abstract public function onClose(Closure $onClose): void
```

- `@param` \Closure(): void $onClose run once the stream closes, at once if it is closed already

## ReadsInChunks

`trait Raphp\Stream\ReadsInChunks`

Iterating a readable stream gives its chunks, until its end. For classes that implement `ReadableStream` and
`\IteratorAggregate`.

### ReadsInChunks::getIterator()

```php
public function getIterator(): Generator
```

- `@return` \Generator<int, string, void, void>

## StreamException

`class Raphp\Stream\StreamException` extends `RuntimeException`

A stream failed: the other side went away, or the bytes could not be read or written.

## WritableBuffer

`final class Raphp\Stream\WritableBuffer` implements `Raphp\Stream\WritableStream`

A writable stream that keeps what is written in memory; `buffer()` gives all of it once the stream is ended.

### WritableBuffer::__construct()

```php
public function __construct()
```

### WritableBuffer::write()

```php
public function write(string $bytes): void
```

- `@throws` ClosedException when the stream is ended

### WritableBuffer::end()

```php
public function end(): void
```

### WritableBuffer::isWritable()

```php
public function isWritable(): bool
```

### WritableBuffer::buffer()

```php
public function buffer(?Raphp\Async\Cancellation $cancellation = NULL): string
```

Everything written, once the stream is ended or closed (it waits until then).

### WritableBuffer::close()

```php
public function close(): void
```

### WritableBuffer::isClosed()

```php
public function isClosed(): bool
```

### WritableBuffer::onClose()

```php
public function onClose(Closure $onClose): void
```

## WritableResourceStream

`final class Raphp\Stream\WritableResourceStream` implements `Raphp\Stream\WritableStream`

A writable PHP stream resource (a socket, a pipe, a file) written without blocking: `write()` writes what the
resource takes at once and waits on the event loop for the rest. Writes are made in the order they were called.

### WritableResourceStream::__construct()

```php
public function __construct(mixed $resource)
```

- `@param` resource $resource a stream open for writing; it is made non-blocking
- `@throws` \InvalidArgumentException when it is not a writable stream

### WritableResourceStream::write()

```php
public function write(string $bytes): void
```

Writes the bytes; returns once they are all handed to the resource.

- `@throws` ClosedException when the stream is closed or ended
- `@throws` StreamException when writing fails (the other side went away)

### WritableResourceStream::end()

```php
public function end(): void
```

Writes nothing more: the stream closes once what is queued is written.

### WritableResourceStream::isWritable()

```php
public function isWritable(): bool
```

### WritableResourceStream::close()

```php
public function close(): void
```

Closes at once: writes still queued fail with a ClosedException.

### WritableResourceStream::isClosed()

```php
public function isClosed(): bool
```

### WritableResourceStream::onClose()

```php
public function onClose(Closure $onClose): void
```

### WritableResourceStream::unreference()

```php
public function unreference(): void
```

### WritableResourceStream::reference()

```php
public function reference(): void
```

### WritableResourceStream::__destruct()

```php
public function __destruct()
```

## WritableStream

`interface Raphp\Stream\WritableStream`

Where bytes are written: `write()` returns once the bytes are handed on (it waits while the other side is slow),
`end()` writes nothing more and closes.

### WritableStream::write()

```php
abstract public function write(string $bytes): void
```

- `@throws` ClosedException when the stream is closed or ended
- `@throws` StreamException when writing fails

### WritableStream::end()

```php
abstract public function end(): void
```

Writes nothing more: the stream closes once what is queued is written.

### WritableStream::isWritable()

```php
abstract public function isWritable(): bool
```

### WritableStream::close()

```php
abstract public function close(): void
```

Closes at once; writes still waiting fail.

### WritableStream::isClosed()

```php
abstract public function isClosed(): bool
```

### WritableStream::onClose()

```php
abstract public function onClose(Closure $onClose): void
```

- `@param` \Closure(): void $onClose run once the stream closes, at once if it is closed already
