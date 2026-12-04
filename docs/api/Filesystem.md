# `Raphp\Filesystem`

Generated from the code; do not edit by hand ([index](README.md)).

## CooperativeFilesystem

`final readonly class Raphp\Filesystem\CooperativeFilesystem` implements `Raphp\Filesystem\Filesystem`

The default `Filesystem`: ordinary PHP file functions, used in small pieces, with the event loop
given a turn in between (FRAMEWORK 3.3).

PHP cannot read a regular file without blocking: a file is always "ready", so the loop has nothing to
wait for, and the real asynchronous routes need ext-eio, ext-uv or helper processes. Raphp takes
none of those by default (the helper processes of amphp/parallel are not tied to their master's
life, finding F46). Instead, work is done in chunks, and after `$slice` seconds of it the loop gets a
turn, so timers, other connections and the rest of the application keep running. A single chunk can
still block for as long as the disk takes to deliver it, so on a very slow or remote disk the loop
stalls for that long.

Constants:

- `DEFAULT_CHUNK_BYTES = 65536`
- `DEFAULT_SLICE = 0.002`: Seconds of file work between two turns of the event loop (my number, see docs/BENCHMARKS.md).

### CooperativeFilesystem::__construct()

```php
public function __construct(int $chunkBytes = self::DEFAULT_CHUNK_BYTES, private float $slice = self::DEFAULT_SLICE)
```

- `@param` int $chunkBytes bytes moved per read or write call, at least 1
- `@param` float $slice seconds of work before the event loop gets a turn; 0 gives it one after every chunk
- `@throws` InvalidArgumentException when a value is not usable

### CooperativeFilesystem::read()

```php
public function read(string $path, ?Raphp\Async\Cancellation $cancellation = NULL, ?int $maxBytes = NULL): string
```

### CooperativeFilesystem::write()

```php
public function write(
    string $path,
    string $contents,
    ?Raphp\Async\Cancellation $cancellation = NULL,
    bool $append = false,
): void
```

### CooperativeFilesystem::openRead()

```php
public function openRead(string $path): Raphp\Stream\ReadableStream
```

### CooperativeFilesystem::stat()

```php
public function stat(string $path, bool $followLinks = true): Raphp\Filesystem\FileStat
```

### CooperativeFilesystem::list()

```php
public function list(string $path, ?Raphp\Async\Cancellation $cancellation = NULL): array
```

## CooperativeReadStream

`final class Raphp\Filesystem\CooperativeReadStream` implements `Raphp\Stream\ReadableStream`, `IteratorAggregate`, `Amp\Closable`, `Traversable`, `Amp\ByteStream\ReadableStream`

A file read in chunks, the way `CooperativeFilesystem` works: after each slice of work the
event loop gets a turn. Unlike `Filesystem::read()` it never holds more than one chunk, so it is
the way to handle a large file.

- `@implements` IteratorAggregate<int, string>

### CooperativeReadStream::__construct()

```php
public function __construct(
    mixed $handle,
    private readonly string $path,
    private readonly int $chunkBytes,
    float $slice,
)
```

- `@param` resource $handle an open file, owned by the stream from now on
- `@param` int<1, max> $chunkBytes

### CooperativeReadStream::read()

```php
public function read(?Amp\Cancellation $cancellation = NULL): ?string
```

### CooperativeReadStream::isReadable()

```php
public function isReadable(): bool
```

### CooperativeReadStream::close()

```php
public function close(): void
```

### CooperativeReadStream::isClosed()

```php
public function isClosed(): bool
```

### CooperativeReadStream::onClose()

```php
public function onClose(Closure $onClose): void
```

### CooperativeReadStream::__destruct()

```php
public function __destruct()
```

### CooperativeReadStream::getIterator()

```php
public function getIterator(): Generator
```

- `@return` \Generator<int, string, void, void>

## FileNotFoundException

`final class Raphp\Filesystem\FileNotFoundException` extends `Raphp\Filesystem\FilesystemException`

There is nothing at the path.

## FileStat

`final readonly class Raphp\Filesystem\FileStat`

What the filesystem says about a path.

### FileStat::__construct()

```php
public function __construct(
    public Raphp\Filesystem\FileType $type,
    public int $size,
    public int $permissions,
    public int $modified,
)
```

- `@param` int $permissions the permission bits, for example 0644 (not the file type bits)
- `@param` int $modified seconds since the epoch

## FileType

`enum Raphp\Filesystem\FileType`: `string`

Cases:

- `File = 'file'`
- `Directory = 'directory'`
- `Link = 'link'`
- `Other = 'other'`: A device, a socket, a pipe.

## Filesystem

`interface Raphp\Filesystem\Filesystem`

Files and directories for application code, in place of the blocking PHP built-ins (FRAMEWORK 3.3).

Every method that can take long accepts a `Cancellation` and lets the event loop run while it
works. Implementations decide how; the default one, `CooperativeFilesystem`, works in small
slices. Watching a path for changes is not part of this interface yet: it needs inotify, ext-eio or
ext-uv, and none is required.

### Filesystem::read()

```php
abstract public function read(string $path, ?Raphp\Async\Cancellation $cancellation = NULL, ?int $maxBytes = NULL): string
```

The whole content of a file. It is for files that fit comfortably in memory (settings, source,
small data). Putting the pieces together into one string is a single copy that no implementation
can spread over turns of the event loop; measured on the development laptop, a 32 MiB file
stalls the loop for 50 to 90 ms at the end, takes three to six times as long as the built-in
`file_get_contents()`, and needs about twice its size in memory. For a large file use
`self::openRead()`.

- `@param` int|null $maxBytes refuse a file larger than this, so a caller cannot be made to hold a huge file by accident
- `@throws` FileNotFoundException when there is no such file
- `@throws` FilesystemException when it cannot be read, is a directory, or is larger than `$maxBytes`
- `@throws` CancelledException

### Filesystem::openRead()

```php
abstract public function openRead(string $path): Raphp\Stream\ReadableStream
```

Opens a file for reading in chunks, holding no more than one chunk at a time. The event loop
runs between chunks.

- `@throws` FileNotFoundException when there is no such file
- `@throws` FilesystemException when it cannot be opened or is a directory

### Filesystem::write()

```php
abstract public function write(
    string $path,
    string $contents,
    ?Raphp\Async\Cancellation $cancellation = NULL,
    bool $append = false,
): void
```

Writes a file, replacing its content (or adding to the end when `$append` is set). The write is
not atomic: a failure or a cancellation part way leaves the part already written.

- `@throws` FilesystemException when it cannot be written
- `@throws` CancelledException

### Filesystem::stat()

```php
abstract public function stat(string $path, bool $followLinks = true): Raphp\Filesystem\FileStat
```

- `@param` bool $followLinks false describes a symbolic link itself instead of what it points to
- `@throws` FileNotFoundException when there is nothing at the path
- `@throws` FilesystemException

### Filesystem::list()

```php
abstract public function list(string $path, ?Raphp\Async\Cancellation $cancellation = NULL): array
```

The names (not paths) in a directory, sorted, without "." and "..".

- `@return` list<string>
- `@throws` FileNotFoundException when there is no such directory
- `@throws` FilesystemException when it is not a directory or cannot be read
- `@throws` CancelledException

## FilesystemException

`class Raphp\Filesystem\FilesystemException` extends `RuntimeException`

A file operation failed. The message names the path and the reason PHP gave.

## Path

`final class Raphp\Filesystem\Path`

POSIX path helpers (plan P8.1): pure string work, nothing is looked up on disk, so `..` is resolved by the text and
a symbolic link is not followed. For a path from outside (a request, an archive entry, a message) use
`self::within()`, which keeps it inside a directory.

### Path::normalize()

```php
public static function normalize(string $path): string
```

`.` and empty segments removed, `..` resolved against what precedes it, no trailing slash: `/a//b/./c/../d/` is
`/a/b/d`. Above the root stays at the root (`/../a` is `/a`); a relative path keeps its leading `..`
(`../a/../b` is `../b`). An empty path is `.`.

### Path::join()

```php
public static function join(string $first, string ...$rest): string
```

The parts joined with `/`, then normalized. A part that starts with `/` does not start again from the root (as
in Python): `join('/srv', '/etc')` is `/srv/etc`.

### Path::isAbsolute()

```php
public static function isAbsolute(string $path): bool
```

### Path::relative()

```php
public static function relative(string $from, string $to): string
```

The path from the directory `$from` to `$to`, both absolute: `relative('/srv/app', '/srv/data/x')` is
`../data/x`; the same path is `.`.

- `@throws` InvalidArgumentException when either path is relative

### Path::within()

```php
public static function within(string $root, string $untrusted): string
```

`$untrusted`, a relative path from outside, joined to the directory `$root` and kept inside it: `within('/srv/files',
'a/b.txt')` is `/srv/files/a/b.txt`; `../../etc/passwd`, `a/../../x` and a NUL byte are refused. The root
itself (`''`, `.`) is allowed. A leading `/` is taken as relative to the root, as a URL path would be.

Lexical only: a symbolic link inside `$root` can still point outside. Where links are possible and matter, check
the `realpath()` of the result too.

- `@throws` InvalidArgumentException when `$root` is not absolute, or the path has a NUL byte or leaves the root
