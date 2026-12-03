# Files and Paths

`Raphp\Filesystem\Filesystem` reads and writes files without stalling the event loop, and `Raphp\Filesystem\Path`
works with path strings safely. Use them instead of `file_get_contents()` and friends in a long-running Raphp process.

## Introduction

PHP cannot read a regular file without blocking: while `file_get_contents()` runs, no timer, request or signal is
handled. [`CooperativeFilesystem`](../api/Filesystem.md#cooperativefilesystem), the default implementation, works in chunks of 64 KiB and gives the loop a turn after
about 2 ms of work. A single chunk can still block for as long as a slow disk takes. See
[the event loop](event-loop.md) for why this matters.

## Reading and writing

The sample writes into a `data` folder beside the script. `write()` does not create folders, so make it first, for
example `mkdir -p apps/notes/data` for a script saved as `apps/notes/main.php`.

```php
<?php

declare(strict_types=1);

use Raphp\Filesystem\CooperativeFilesystem;
use Raphp\Filesystem\Path;

require __DIR__ . '/../../vendor/autoload.php';

$files = new CooperativeFilesystem();
$notes = Path::join(__DIR__, 'data', 'notes.txt');

$files->write($notes, "first\nsecond\n");
$files->write($notes, "third\n", append: true);

echo $files->read($notes, maxBytes: 1024 * 1024);   // first, second, third
```

- `write()` replaces the file, or adds to its end with `append: true`. It is **not atomic**: a failure or a
  cancellation part way leaves what was already written.
- `read()` returns the whole file as one string. It is meant for small files. Joining the pieces at the end is one
  step that cannot be split, so a 32 MiB file stalls the loop for tens of milliseconds. For large files, use
  [a stream](#reading-a-large-file).
- Pass `maxBytes` whenever the file comes from outside. A larger file throws `FilesystemException` instead of filling
  memory.
- `read()`, `write()` and `list()` take an optional `Cancellation` as well.

In an application built with the [container](container.md), ask for `Filesystem` in your constructor instead of
creating `CooperativeFilesystem` yourself. Your tests can then give a fake.

## Listing a directory and reading file details

```php
print_r($files->list(Path::join(__DIR__, 'data')));   // ['notes.txt']

$stat = $files->stat($notes);
echo "{$stat->type->value}, {$stat->size} bytes, mode ", decoct($stat->permissions), "\n";   // file, 19 bytes, mode 644
```

- `list()` gives the names (not paths) in a directory, sorted, without `.` and `..`.
- `stat()` returns a `FileStat` with `type` (a `FileType`: `File`, `Directory`, `Link` or `Other`), `size`,
  `permissions` (such as `0644`) and `modified` (a Unix timestamp). Pass `followLinks: false` to describe a symbolic
  link itself.

## Reading a large file

`openRead()` gives an Amp `ReadableStream` that holds one chunk at a time. `Raphp\Stream\LineReader` reads it line by
line:

```php
use Raphp\Stream\LineReader;

$stream = $files->openRead($notes);
foreach ((new LineReader(maxLineBytes: 4096))->lines($stream) as $number => $line) {
    echo "{$number}: {$line}\n";   // 0: first, 1: second, 2: third
}
```

- Lines come without their line ending. `\r\n` works too. A last line without a newline is still delivered.
- A line longer than `maxLineBytes` (default 1 MiB) throws `Raphp\Stream\LineTooLongException`, so input without
  newlines cannot fill memory.
- `->pipeline($stream)` gives the same lines as an `amphp/pipeline` pipeline, for `map()`, `filter()` and the rest.

A stream from `openRead()` also works with [compression](compression.md) and with `Blob::fromStream()` for
[workers](large-payloads.md#sending-big-data-with-a-blob).

## Errors

| Exception | When |
|---|---|
| `Raphp\Filesystem\FileNotFoundException` | there is no such file or directory |
| `Raphp\Filesystem\FilesystemException` | anything else: a directory where a file is expected, no permission, over `maxBytes` |

`FileNotFoundException` extends `FilesystemException`, so one `catch (FilesystemException)` covers both. The message
names the path:

```
cannot read /srv/app/data/missing.txt: no such file
cannot read /srv/app/data/notes.txt: it is 19 bytes, more than the limit of 4
cannot read /srv/app/data: it is a directory
```

> **Note:** there is no delete, rename, mkdir or copy yet. The PHP built-ins (`unlink()`, `rename()`, `mkdir()`) are
> fast on a local disk; keep them out of tight loops. Watching a path for changes is not available either.

## Working with paths

[`Path`](../api/Filesystem.md#path) does POSIX path work on strings only. Nothing is looked up on disk, and symbolic links are not followed.

```php
use Raphp\Filesystem\Path;

echo Path::normalize('/srv/app/./logs/../cache/'), "\n";   // /srv/app/cache
echo Path::join('/srv', '/etc', 'x'), "\n";                // /srv/etc/x
echo Path::relative('/srv/app', '/srv/data/x'), "\n";      // ../data/x
var_dump(Path::isAbsolute('a/b'));                         // false
```

`join()` never starts again from the root: a part that begins with `/` is still joined under the first. `relative()`
needs two absolute paths and throws `InvalidArgumentException` otherwise.

### Keeping an outside path inside a directory

Use `Path::within()` for any path that comes from outside: a URL, a message, an archive entry.

```php
echo Path::within('/srv/files', 'a/b.txt'), "\n";    // /srv/files/a/b.txt
echo Path::within('/srv/files', '/a/b.txt'), "\n";   // /srv/files/a/b.txt (a leading / is taken as relative)

Path::within('/srv/files', '../../etc/passwd');
// InvalidArgumentException: "../../etc/passwd" leaves its root directory
```

A path that climbs out of the root, or holds a NUL byte, throws `InvalidArgumentException`. The root itself (`''` or
`.`) is allowed.

> **Warning:** `within()` is lexical. A symbolic link inside the root can still point outside it. Where links are
> possible, also check that `realpath()` of the result starts with the root.
