# `Raphp\Runtime\Libc`

Generated from the code; do not edit by hand ([index](README.md)).

## DescriptorGuard

`final class Raphp\Runtime\Libc\DescriptorGuard`

Makes every open descriptor from a number up close-on-exec, so that a process started next inherits only the
descriptors it is explicitly given (R17, D51).

Why it is needed: `proc_open` passes on every descriptor that is not close-on-exec. PHP itself leaves some like
that (the main script's file, the opcache lock, an epoll and an eventfd: F59), PHP's `php://fd/N` makes a
duplicate that is not (the shim's wake-up descriptor), and the window system's libraries in the shim open
connections that Raphp does not control. A sweep just before the start covers all of them, whoever made them.
The descriptors a child is meant to have (its standard streams, the channel on 3) are named in the
`proc_open` call, which gives them to the child whatever their own flag.

It uses the `close_range(first, last, CLOSE_RANGE_CLOEXEC)` system call (Linux 5.11), through `syscall()` and not
glibc's wrapper (glibc 2.34): a standalone binary is built for glibc 2.17, and FFI resolves every declared function
when it loads, so a declared `close_range` alone would fail there (F75). Where the kernel lacks it, one `fcntl` per
descriptor listed in `/proc/self/fd`. A descriptor
another thread opens during the sweep is missed; libraries that open close-on-exec, as they should, never need it.

On macOS (plan P10.13) there is no `close_range`: one `fcntl` per descriptor listed in `/dev/fd`, through the C
library the process already has. Windows has no descriptors to sweep: there it does nothing, and what a worker
inherits is the handles the master made inheritable (F123).

### DescriptorGuard::__construct()

```php
public function __construct(
    private readonly bool $useCloseRange = true,
    private readonly ?string $library = Raphp\Runtime\Libc\PHP_OS_FAMILY === 'Linux' ? 'libc.so.6' : null,
    private readonly string $system = Raphp\Runtime\Libc\PHP_OS_FAMILY,
)
```

- `@param` bool $useCloseRange false goes straight to the descriptor-by-descriptor way (the one for an older kernel; tests use it)
- `@param` string $library the C library to load (tests give one that does not exist, to see what happens when libc is not usable)

### DescriptorGuard::closeOnExecFrom()

```php
public function closeOnExecFrom(int $first = 3): void
```

- `@param` int $first the lowest descriptor to mark; 3 keeps standard input, output and error as they are
- `@throws` LibcException when libc cannot be used or neither way works

## LibcException

`final class Raphp\Runtime\Libc\LibcException` extends `Raphp\Error\RaphpException`

A call into the C library is not possible here (no FFI, no libc) or failed.

## MemoryFile

`final class Raphp\Runtime\Libc\MemoryFile`

A file that lives only in memory (`memfd_create`), so that a native library carried inside a standalone binary can
be loaded without being written to a disk (plan P6.5): `dlopen` of `/proc/self/fd/N` loads it. Proven in Phase 0
(P0.7) for the headless shim.

The descriptor is close-on-exec (`MFD_CLOEXEC`): a worker started later never inherits it. `memfd_create` is
called through `syscall()`, because glibc's wrapper came only in 2.27 and a standalone binary is built for 2.17
(F75). x86_64 only, like the binaries.

Once filled, a memory file is **sealed** (P8.4): no one, this process included, can write, grow or shrink it any more,
even through `/proc/PID/fd/N` opened for writing, so what was checked (a shim's checksum, a blob's size) stays what
is used. `self::create()` seals; a file filled with `self::append()` is sealed by `self::seal()`, and
`self::openOf()` takes only a sealed one. An object holding a descriptor cannot be cloned: a copy would close
it a second time, perhaps when its number belongs to another file.

### MemoryFile::__destruct()

```php
public function __destruct()
```

### MemoryFile::create()

```php
public static function create(string $name, string $bytes, string $library = 'libc.so.6'): Raphp\Runtime\Libc\MemoryFile
```

Makes a memory file holding `$bytes`.

- `@throws` LibcException when memory files cannot be made here (another architecture, an old kernel, no FFI)

### MemoryFile::createEmpty()

```php
public static function createEmpty(string $name, string $library = 'libc.so.6'): Raphp\Runtime\Libc\MemoryFile
```

Makes an empty memory file, to be filled with `self::append()` (plan P8.3: a payload written piece by
piece, never held whole).

- `@throws` LibcException when memory files cannot be made here (another architecture, an old kernel, no FFI)

### MemoryFile::append()

```php
public function append(string $bytes): void
```

Adds bytes at the end.

- `@throws` LibcException when the write fails (out of memory, or closed)

### MemoryFile::seal()

```php
public function seal(): void
```

Seals the file: from now on no one can write, grow or shrink it, nor change the seals.

- `@throws` LibcException when the kernel refuses (it is closed, or someone holds a writable shared mapping of it)

### MemoryFile::size()

```php
public function size(): int
```

The bytes written so far.

### MemoryFile::descriptor()

```php
public function descriptor(): int
```

- `@throws` LibcException when it is closed

### MemoryFile::openOf()

```php
public static function openOf(int $pid, int $descriptor, string $name, string $library = 'libc.so.6')
```

Opens, read-only, a memory file that another process of this user holds: `/proc/PID/fd/FD`. What was opened is
then checked, not the path again: a sealed memory file called `$name` (the number could otherwise have been
reused for another file of that process, even between a check and the open).
PHP's own `fopen()` cannot open such a link (F76), so `open()` goes through FFI and PHP gets a copy of the
descriptor (`php://fd`).

- `@return` resource a readable stream at offset 0, its own; close it with `fclose()`
- `@throws` LibcException when it is not there, is not that memory file, or cannot be opened

### MemoryFile::path()

```php
public function path(): string
```

The path through which the file can be opened or loaded while it is open.

### MemoryFile::close()

```php
public function close(): void
```

Lets the descriptor go; a library already loaded from it stays loaded.

## ParentDeathSignal

`final class Raphp\Runtime\Libc\ParentDeathSignal`

Asks the kernel to send this process a signal when its parent dies, with `prctl(PR_SET_PDEATHSIG)`
(FRAMEWORK 5.6). It works even when the parent is killed with SIGKILL and runs no cleanup.

This lives in the runtime's own libc namespace and does not use the UI package, so a headless
worker never loads the shim. It needs ext-ffi and a loadable `libc.so.6` (a glibc system).

macOS has no such request (plan P10.13): the worker watches its parent with `kqueue` (`EVFILT_PROC`, `NOTE_EXIT`)
on its event loop and sends itself the signal when the parent ends; without `kqueue` it looks at its parent pid
once a second. Both watchers are unreferenced, so they never keep the loop alive. On Windows it does nothing: the
master puts each worker in a job object that ends it with the master (`Process\Internal\WindowsJob`).

### ParentDeathSignal::arm()

```php
public function arm(int $signal = 15): void
```

- `@param` int $signal the signal to receive when the parent dies; SIGTERM unless told otherwise
- `@throws` LibcException when FFI or libc is not available, or the call fails
