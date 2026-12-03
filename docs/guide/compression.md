# Compression

`Raphp\Stream\CompressingStream` and `DecompressingStream` compress and decompress any Amp `ReadableStream` as it is
read: a file from `openRead()`, a request body, a socket. Memory stays small whatever the length of the data, and
decompression always has a size limit, so data from anyone is safe to open.

## Compressing

```php
<?php

declare(strict_types=1);

use Amp\ByteStream\ReadableBuffer;
use Raphp\Stream\CompressingStream;
use function Amp\ByteStream\buffer;

require __DIR__ . '/../../vendor/autoload.php';

$text = str_repeat("a line of log\n", 10_000);
$gzip = buffer(new CompressingStream(new ReadableBuffer($text)));
echo strlen($text), ' bytes became ', strlen($gzip), "\n";   // 140000 bytes became 323
```

The output is standard gzip: `gzdecode($gzip)` gives the text back. `ReadableBuffer` turns a string into a stream, and
`buffer()` reads a stream to its end.

The constructor of [`CompressingStream`](../api/Stream.md#compressingstream) takes:

| Argument | Default | Meaning |
|---|---|---|
| `$source` | | the stream to compress |
| `$format` | `CompressionFormat::Gzip` | `Gzip` (files, HTTP `gzip`), `Zlib` (HTTP `deflate`) or `Raw` (bare deflate, inside other formats) |
| `$level` | -1 | 0 (stored) to 9 (smallest); -1 is zlib's default, 6 |
| `$flushEachChunk` | false | emit each source chunk at once, for a live feed the reader must see now; costs some size |

```php
use Raphp\Stream\CompressionFormat;

$zlib = buffer(new CompressingStream(new ReadableBuffer('hello'), CompressionFormat::Zlib, level: 9));
var_dump(gzuncompress($zlib));   // "hello"
```

## Decompressing

`DecompressingStream` **requires** `maxBytes`, the most output it will produce. It stops a small "bomb" (a few
kilobytes that inflate to gigabytes) from filling memory or disk:

```php
use Raphp\Stream\CompressionException;
use Raphp\Stream\DecompressingStream;

$back = buffer(new DecompressingStream(new ReadableBuffer($gzip), maxBytes: 1024 * 1024));
var_dump($back === $text);   // true

try {
    buffer(new DecompressingStream(new ReadableBuffer($gzip), maxBytes: 1000));
} catch (CompressionException $e) {
    echo $e->getMessage(), "\n";   // the data is larger than 1000 bytes once decompressed
}
```

Pick `maxBytes` from what you expect, not from what the data claims. The format is the third argument, gzip by
default: `new DecompressingStream($source, 100, CompressionFormat::Raw)`.

Every failure is a `Raphp\Stream\CompressionException`, and the stream is closed:

| Message | Cause |
|---|---|
| `the data is larger than N bytes once decompressed` | more output than `maxBytes` |
| `the compressed data was cut short (it ends before its end marker)` | truncated input |
| `there is more data after the end of the compressed stream` | trailing bytes, or several gzip files joined (`cat a.gz b.gz`) |

Corrupt data fails too. Amp's own decompressing stream would return what it got and report a clean end in these
cases; this one does not.

## Working with large streams

`buffer()` holds the whole result in memory. For large data, keep it a stream and pass it on with
`Amp\ByteStream\pipe()`:

```php
use Raphp\Filesystem\CooperativeFilesystem;
use function Amp\ByteStream\pipe;

$files = new CooperativeFilesystem();
pipe(new CompressingStream($files->openRead('/var/log/app.log')), $socket);   // $socket: any Amp WritableStream
```

Each read of a `DecompressingStream` gives at most about 1 MiB, however well the data compresses. A
`CompressingStream` holds one source chunk and zlib's state (about 256 KiB). See [files and paths](filesystem.md) for
`openRead()` and [sockets](networking.md) for socket streams.

> **Note:** there is no one-shot helper. For small strings already in memory, PHP's `gzencode()` and `gzdecode()` are
> fine; for data from outside, use `DecompressingStream` with a limit, since `gzdecode()` has none by default.

The HTTP server compresses its responses itself (see [responses](responses.md)); you do not need these classes for
that.
