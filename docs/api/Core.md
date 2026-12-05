# `Raphp\Core`

Generated from the code; do not edit by hand ([index](README.md)).

## Kernel

`final class Raphp\Core\Kernel`

The process's lifetime: starts the application inside the event loop, turns signals and
uncaught errors into an orderly shutdown, and returns the exit code (FRAMEWORK 4.5, 4.7).

It is the same for a master and for a worker (decision O12): an uncaught exception is
logged, the shutdown hooks run, and the exit code is non-zero, so a supervisor can restart a
worker.

Exit codes: `self::EXIT_OK` when the application's main returns or stop() is called
with 0; `self::EXIT_ERROR` after an uncaught exception or a failed shutdown hook;
`self::EXIT_SIGINT` (130) and `self::EXIT_SIGTERM` (143) after those signals,
following the 128 + signal convention; or the code given to `self::stop()`.
The first reason to stop decides the code.

Shutdown hooks run one at a time, last registered first, so something acquired later is
released earlier. Together they get a time budget (default 5 seconds). A hook that fails is
logged and the rest still run. A hook that runs out of the budget is logged and abandoned.
Either makes an otherwise clean exit code non-zero. A second SIGINT or SIGTERM while
shutting down does not wait: it ends the process at once with that signal's code.

The main closure is the application's lifetime. When it returns, the process shuts down. A
server that should keep running calls `self::awaitStop()` to wait until a stop is
requested.

Signals need ext-pcntl on Linux and macOS. On Windows, which has no signals, Ctrl+C and Ctrl+Break in the console
count as SIGINT (`sapi_windows_set_ctrl_handler`, plan P10.13).

Constants:

- `EXIT_OK = 0`
- `EXIT_ERROR = 1`
- `EXIT_SIGINT = 130`
- `EXIT_SIGTERM = 143`

Properties:

- `?Closure $extensionLoaded`: How `self::run()` asks whether an extension is loaded; a test sets it to run without one.

### Kernel::__construct()

```php
public function __construct(
    private readonly Psr\Log\LoggerInterface $logger,
    private readonly float $shutdownTimeout = self::DEFAULT_SHUTDOWN_TIMEOUT,
    ?Closure $forceExit = NULL,
)
```

- `@param` float $shutdownTimeout seconds the shutdown hooks may take together
- `@param` (Closure(int): mixed)|null $forceExit how a second signal ends the process; the default is exit(). Tests may replace it.

### Kernel::onShutdown()

```php
public function onShutdown(Closure $hook, string $name = 'hook'): void
```

Registers work to do at shutdown. Hooks run last registered first.

- `@param` Closure(): mixed $hook may suspend; it runs inside a Fiber

### Kernel::run()

```php
public function run(Closure $main): int
```

Runs the application until it returns or a stop is requested, then runs the shutdown
hooks and returns the exit code. Call it once, from outside the event loop.

- `@param` Closure(self): mixed $main
- `@throws` LogicException when the kernel is already running

### Kernel::stop()

```php
public function stop(int $exitCode = self::EXIT_OK): void
```

Asks for a shutdown. The first request decides the exit code; later ones are ignored.

### Kernel::awaitStop()

```php
public function awaitStop(): void
```

Suspends the current Fiber until a stop is requested, then returns. Returns at once if
one was already requested.

### Kernel::isStopping()

```php
public function isStopping(): bool
```
