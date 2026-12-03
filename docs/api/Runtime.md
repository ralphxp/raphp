# `Raphp\Runtime`

Generated from the code; do not edit by hand ([index](README.md)).

## Accelerator

`enum Raphp\Runtime\Accelerator`: `string`

The optional PHP extensions that make asynchronous I/O faster (FRAMEWORK 3.3). None is required:
everything works without them.

Cases:

- `Uv = 'uv'`: libuv: an event-loop driver, chosen by Revolt before ext-ev and ext-event.
- `Ev = 'ev'`: libev: an event-loop driver.
- `Event = 'event'`: libevent: an event-loop driver.
- `Eio = 'eio'`: libeio: asynchronous file operations. Raphp has no filesystem driver for it yet.

### Accelerator::loopDriver()

```php
public function loopDriver(): ?string
```

The class of the Revolt event-loop driver that this extension provides, or null when it provides none.

### Accelerator::usedByRaphp()

```php
public function usedByRaphp(): bool
```

Whether Raphp makes any use of the extension if it is loaded.

## Accelerators

`final readonly class Raphp\Runtime\Accelerators`

Which optional accelerators are present, and which event-loop driver is actually running (plan P2B.4).

Raphp selects nothing itself. Revolt picks a driver when the loop is first used: ext-uv, else ext-ev,
else ext-event, else its own `stream_select` driver, unless the `REVOLT_DRIVER` environment variable
names a class. So loading an extension is enough, and removing it changes nothing but speed. This class
reports the result, for `rlm doctor` (Phase 5) and for anyone who wants a line in the log.

ext-eio is detected and reported but not used: Raphp's filesystem service
(`\Raphp\Filesystem\CooperativeFilesystem`) works in slices and has no eio variant yet.

### Accelerators::__construct()

```php
public function __construct(private Closure $extensionLoaded, private string $loopDriver)
```

- `@param` Closure(string): bool $extensionLoaded whether a PHP extension is loaded
- `@param` class-string|string $loopDriver the class of the running event-loop driver

### Accelerators::current()

```php
public static function current(): Raphp\Runtime\Accelerators
```

What this process has. Calling it starts the event loop's driver selection if that has not happened.

### Accelerators::loaded()

```php
public function loaded(): array
```

The accelerators whose extension is loaded.

- `@return` list<Accelerator>

### Accelerators::loopDriver()

```php
public function loopDriver(): string
```

The class of the event-loop driver in use.

### Accelerators::loopAccelerator()

```php
public function loopAccelerator(): ?Raphp\Runtime\Accelerator
```

The accelerator behind the running driver, or null when it is Revolt's own `stream_select` driver
(or a driver Raphp does not know).

### Accelerators::loopIsAccelerated()

```php
public function loopIsAccelerated(): bool
```

Whether the loop runs on one of the extensions.

### Accelerators::unused()

```php
public function unused(): array
```

Loaded accelerators that the running loop does not use, because Revolt prefers another one or
`REVOLT_DRIVER` names a different driver; ext-eio is always one of these when loaded.

- `@return` list<Accelerator>

### Accelerators::summary()

```php
public function summary(): string
```

One line for a log or a diagnostic.
