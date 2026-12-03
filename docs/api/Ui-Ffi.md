# `Raphp\Ui\Ffi`

Generated from the code; do not edit by hand ([index](README.md)).

## AbiVersion

`final readonly class Raphp\Ui\Ffi\AbiVersion`

The ABI version of the shim library, `major << 16 | minor` (docs/protocol/shim-abi.md).

While the major number is 0 the ABI is not stable and only the very same version is accepted. From 1 on, the
library may have the same major and a minor at least as high as the one PHP needs (a minor bump only
adds functions).

### AbiVersion::__construct()

```php
public function __construct(public int $major, public int $minor)
```

### AbiVersion::fromInt()

```php
public static function fromInt(int $packed): Raphp\Ui\Ffi\AbiVersion
```

### AbiVersion::toInt()

```php
public function toInt(): int
```

### AbiVersion::isSatisfiedBy()

```php
public function isSatisfiedBy(Raphp\Ui\Ffi\AbiVersion $found): bool
```

Whether a library of version `$found` can be used by PHP code that needs this version.

### AbiVersion::__toString()

```php
public function __toString(): string
```

## Frame

`final readonly class Raphp\Ui\Ffi\Frame`

The picture of a headless window: RGBA, four bytes a pixel, rows from the top.

### Frame::__construct()

```php
public function __construct(public int $width, public int $height, public string $pixels)
```

## Library

`final readonly class Raphp\Ui\Ffi\Library`

A shim library that has been loaded and checked (`Loader`). It starts shims; PHP may start more than
one (the tests do), each with its own UI thread, windows and events.

### Library::ffiCalls()

```php
public function ffiCalls(): int
```

How many of the shim's C functions this library has called so far, for all its shims together. Calls happen
only when PHP sends, reads events, or asks for the diagnostics: none are needed for a frame (the shim draws
and animates on its own), which is what Checkpoint 3 measures with this.

### Library::start()

```php
public function start(array $configuration = []): Raphp\Ui\Ffi\Shim
```

Starts a shim and its UI thread.

- `@param` array<string, mixed> $configuration the settings of `raphp_init` (docs/protocol/shim-abi.md): an empty array means the defaults
- `@throws` ShimException when the shim does not start (a bad setting, or the UI thread cannot be made)

## Loader

`final readonly class Raphp\Ui\Ffi\Loader`

Loads the shim library through PHP's FFI and checks it is the one this code was written for.

Every way it can fail ends in a `ShimLoadException` that says what is wrong and what to do: FFI is not
installed, FFI is switched off or restricted by `ffi.enable`, the header or the library cannot be read, or
the library has another ABI version. `ffi.enable=preload`, PHP's default, already permits `FFI::cdef` in the
command line and micro SAPIs, so no setting has to be changed there (D20).

The ABI version is read first, through a header of one function, so that a library of another version is
reported as that and not as a missing function.

Constants:

- `ABI_MAJOR = 0`: The ABI this code speaks.
- `ABI_MINOR = 4`

### Loader::__construct()

```php
public function __construct(private Psr\Log\LoggerInterface $logger, ?Raphp\Ui\Ffi\AbiVersion $expected = NULL)
```

### Loader::load()

```php
public function load(string $library, string $header): Raphp\Ui\Ffi\Library
```

- `@param` string $library the path of `libraphp.so`
- `@param` string $header  the path of `raphp.h`, the preprocessor-free header that `make header` makes
- `@throws` ShimLoadException

## Shim

`final class Raphp\Ui\Ffi\Shim` implements `Raphp\Ui\Batch\CommandSink`

One running shim, as PHP uses it: commands go in as batches, events come out through the event loop.

- **`send()`** encodes the commands as one batch and hands it to the shim, which applies it on its UI
  thread. It returns at once and returns the batch's id; the end of the batch is the `batch.done` event
  with that id (docs/protocol/shim-commands.md).
- **`listen()`** registers a function for the events. The first one starts a watcher on the shim's wake-up
  descriptor in Revolt's loop. When the descriptor is readable the watcher clears it **first** and then
  drains with `raphp_poll` until it is empty: that order cannot lose a wake-up (the contract of
  `raphp_event_fd`). The events reach each listener in the order they were produced. A listener that throws is
  logged and does not stop the others or the events behind.
- **`close()`** stops watching and stops the shim (bounded: the shim gives up on a stuck UI thread after 3
  seconds). It is safe to call twice, and a shim that PHP forgets is closed when it is destroyed. Events not read
  by then are lost.

Calls after `close()` throw `ShimClosedException`.

### Shim::__destruct()

```php
public function __destruct()
```

### Shim::send()

```php
public function send(array $commands): int
```

Sends a batch of commands.

- `@param` list<array<string, mixed>> $commands objects as docs/protocol/shim-commands.md lists them (use `new \stdClass()` for an empty `props`)
- `@return` int the batch's id, counted up from 1; `batch.done` carries it
- `@throws` ShimClosedException   when the shim is closed or has stopped taking commands
- `@throws` ShimPoisonedException when the shim failed earlier
- `@throws` ShimException         for a batch the shim refuses (not valid, too large) or that cannot be encoded

### Shim::listen()

```php
public function listen(Closure $listener): void
```

Registers a function for the events, and starts watching for them in the loop if nothing is yet.

- `@param` Closure(ShimEvent): void $listener
- `@throws` ShimClosedException when the shim is closed

### Shim::pump()

```php
public function pump(): void
```

Reads and delivers what is queued now. The watcher calls it; it can also be called directly (the order
of delivery is the same).

### Shim::drain()

```php
public function drain(): array
```

Reads every event that is queued now and returns them, without delivering them to the listeners. Use it
when nobody listens (a test, a tool); mixing it with `listen()` splits the events between the two.

- `@return` list<ShimEvent>
- `@throws` ShimException when the shim hands back something that is not an event

### Shim::diagnostics()

```php
public function diagnostics(): array
```

The shim's counters, as it reports them (docs/protocol/shim-commands.md, "The diagnostic call").

- `@return` array<string, mixed>
- `@throws` ShimClosedException when the shim is closed

### Shim::advance()

```php
public function advance(int $milliseconds = 0): void
```

Headless backend only: moves the shim's clock forward and waits until it has applied everything sent
before and drawn the frames then due. With 0 it is a barrier. It is the one call that waits for the UI
thread (the shim gives up after 10 seconds), so it blocks the event loop while it waits: for tests and
tools, not for the application.

- `@throws` ShimException when the backend is not headless, or the UI thread is stuck

### Shim::frame()

```php
public function frame(int $window): Raphp\Ui\Ffi\Frame
```

Headless backend only: the picture of a window as last drawn (call `advance(0)` first to be sure it is
the one you want).

- `@throws` ShimException for a window that does not exist, or a backend that is not headless

### Shim::isClosed()

```php
public function isClosed(): bool
```

### Shim::close()

```php
public function close(): void
```

## ShimClosedException

`final class Raphp\Ui\Ffi\ShimClosedException` extends `Raphp\Ui\Ffi\ShimException`

The shim has stopped taking commands (`app.quit` was applied, the UI thread ended, or the shim was
closed from PHP). Events can still be read until the shim is closed.

## ShimEvent

`final readonly class Raphp\Ui\Ffi\ShimEvent`

One event from the shim: its `type` and every field it came with (the type included), as decoded from the
shim's JSON line.

### ShimEvent::__construct()

```php
public function __construct(public string $type, public array $fields)
```

- `@param` array<string, mixed> $fields

### ShimEvent::fromLine()

```php
public static function fromLine(string $line): Raphp\Ui\Ffi\ShimEvent
```

- `@throws` ShimException when the line is not a JSON object with a string `type`

## ShimException

`class Raphp\Ui\Ffi\ShimException` extends `Raphp\Error\RaphpException`

A call into the shim failed. `$status` is the shim's `RaphpStatus` (negative), and the message carries
the reason the shim gave through `raphp_last_error`.

### ShimException::__construct()

```php
public function __construct(string $message, public readonly int $status = 0, ?Throwable $previous = NULL)
```

## ShimLoadException

`final class Raphp\Ui\Ffi\ShimLoadException` extends `Raphp\Error\RaphpException`

The shim library could not be made ready: PHP's FFI is missing or switched off, the header or the
library cannot be read, or the library speaks another version of the ABI. The message says which, and
what to do about it.

## ShimLocator

`final class Raphp\Ui\Ffi\ShimLocator`

Finds and loads the shim of a packed application (plan P6.5, `docs/build/binary.md`): a phar, or a standalone
binary, which is a phar appended to PHP.

In order:
1. **Embedded.** The package carries the shim at `shim/lib/libraphp.so` with its sha256 beside it. The bytes are
   checked against the sum, put in a memory file and loaded from there: nothing is written to a disk, and the
   application stays one file.
2. **Beside it.** When a memory file cannot be made (an old kernel, another architecture), `libraphp.so` next to
   the package is used, but only if its sha256 is the embedded one: a different shim is never taken silently. It
   is opened once, checked and loaded through that descriptor, so nothing can be put in its place in between.
3. **A bundle** carries only the checksum: `libraphp.so` next to it is read once, checked, and loaded from a memory
   file made of the bytes checked (P8.4).
4. With no checksum at all (a package built with `RAPHP_EMBED_SHIM=none`), `libraphp.so` next to the package, as
   it is.

A shim next to the package is refused when the file or its folder can be changed by other users, or belongs to
another user (root excepted): it is code that will run. The checksum lives in the same package as what it checks,
so it catches damage and a stray file, not someone who can rewrite the package itself.

Constants:

- `EMBEDDED = 'shim/lib/libraphp.so'`

### ShimLocator::__construct()

```php
public function __construct(
    private readonly Raphp\Ui\Ffi\Loader $loader,
    private readonly Psr\Log\LoggerInterface $logger,
    ?Closure $makeMemoryFile = NULL,
)
```

- `@param` (Closure(string, string): MemoryFile)|null $makeMemoryFile how a memory file is made (tests replace it)

### ShimLocator::load()

```php
public function load(string $package, string $besideDir, string $header): Raphp\Ui\Ffi\Library
```

- `@param` string $package the package's root: inside a phar, `phar://...`; the embedded shim is looked for in it
- `@param` string $besideDir the real directory the package is in, for a shim next to it
- `@param` string $header the shim's C header (it may be inside the package)
- `@throws` ShimLoadException when no usable shim is found, saying what was looked for

### ShimLocator::source()

```php
public function source(): ?string
```

Where the last load came from: `memory` (embedded) or `beside` (a file next to the package); null before.

## ShimPoisonedException

`final class Raphp\Ui\Ffi\ShimPoisonedException` extends `Raphp\Ui\Ffi\ShimException`

The shim failed earlier (a panic or a failure of its UI thread) and refuses every call but reading
events and closing. Nothing can be repaired in place: close it and start a new one.
