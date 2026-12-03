# `Raphp\Stream`

Generated from the code; do not edit by hand ([index](README.md)).

## CompressingStream

`final class Raphp\Stream\CompressingStream` implements `Amp\ByteStream\ReadableStream`, `IteratorAggregate`, `Traversable`, `Amp\Closable`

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
    private readonly Amp\ByteStream\ReadableStream $source,
    Raphp\Stream\CompressionFormat $format = \Raphp\Stream\CompressionFormat::Gzip,
    int $level = -1,
    private readonly bool $flushEachChunk = false,
)
```

- `@param` int $level 0 (stored) to 9 (smallest); -1 is zlib's default, 6
- `@throws` InvalidArgumentException when the level is out of range

### CompressingStream::read()

```php
public function read(?Amp\Cancellation $cancellation = NULL): ?string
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
public function getIterator(): Traversable
```

- `@return` \Traversable<int, string>

## CompressionException

`final class Raphp\Stream\CompressionException` extends `Amp\ByteStream\StreamException`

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

`final class Raphp\Stream\DecompressingStream` implements `Amp\ByteStream\ReadableStream`, `IteratorAggregate`, `Traversable`, `Amp\Closable`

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
    private readonly Amp\ByteStream\ReadableStream $source,
    private readonly int $maxBytes,
    Raphp\Stream\CompressionFormat $format = \Raphp\Stream\CompressionFormat::Gzip,
)
```

- `@param` int $maxBytes the most output taken; at least 1
- `@throws` InvalidArgumentException when the limit is below 1

### DecompressingStream::read()

```php
public function read(?Amp\Cancellation $cancellation = NULL): ?string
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
public function getIterator(): Traversable
```

- `@return` \Traversable<int, string>

## LineBuffer

`final class Raphp\Stream\LineBuffer`

Cuts incoming chunks of bytes into lines, for callers that are handed chunks (the output callback of
`\Raphp\Process\ProcessRunner`, a socket's data event). For a stream that can be read, use
`LineReader`.

A line ends at "\n"; one "\r" just before it is dropped too, so "\r\n" works. Other "\r" stay.
Empty lines are lines. The bytes are not interpreted: nothing here assumes UTF-8.

Unlike `Amp\ByteStream\splitLines()` it has a limit: a source that never sends a newline cannot make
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
public function lines(Amp\ByteStream\ReadableStream $stream, ?Raphp\Async\Cancellation $cancellation = NULL): Generator
```

The lines of the stream, one at a time, as they arrive. A last line without a newline is delivered
too; an input that ends with a newline has no extra empty line.

- `@return` Generator<int, string>
- `@throws` LineTooLongException when a line is longer than the limit
- `@throws` CancelledException

### LineReader::pipeline()

```php
public function pipeline(Amp\ByteStream\ReadableStream $stream, ?Raphp\Async\Cancellation $cancellation = NULL): Amp\Pipeline\Pipeline
```

The same lines as an `amphp/pipeline` pipeline, for `map`, `filter`, `take`, `concurrent` and the
rest of what a pipeline offers.

- `@return` Pipeline<string>

## LineTooLongException

`final class Raphp\Stream\LineTooLongException` extends `RuntimeException`

A line is longer than the limit. The line is not delivered, and the reader or buffer that raised
this is finished.

## ProgressStream

`final class Raphp\Stream\ProgressStream` implements `Amp\ByteStream\ReadableStream`, `IteratorAggregate`, `Traversable`, `Amp\Closable`

A stream that tells how far it has been read: wrap a source, pass it to `Amp\ByteStream\pipe()` or
read it yourself, and report to a progress callback, for example a worker's
`\Raphp\Rpc\ProgressReporter` (FRAMEWORK 6.4).

Reports are throttled to one per `$minInterval` seconds, so a fast stream does not flood the
connection with progress events; the end of the stream is always reported, so the last report
is exact. The callback runs inside `read()`: a callback that throws makes `read()` throw.

- `@implements` IteratorAggregate<int, string>

### ProgressStream::__construct()

```php
public function __construct(
    private readonly Amp\ByteStream\ReadableStream $source,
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
public function read(?Amp\Cancellation $cancellation = NULL): ?string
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
public function getIterator(): Traversable
```

- `@return` \Traversable<int, string>
