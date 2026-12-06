# `Raphp\Core`

Generated from the code; do not edit by hand ([index](README.md)).

## App

`final class Raphp\Core\App`

An application in the skeleton's shape (D99): what `bootstrap/app.php` returns, and what the `raphp` command runs.

```php
// bootstrap/app.php
return App::configure(dirname(__DIR__))
    ->withRoutes('routes/web.php')
    ->withWorkers(new AppWorker('passwords', static fn(HandlerRegistry $handlers) => (new SodiumPasswordHasher())->register($handlers), pool: 2))
    ->create();
```

Built, it has read its settings (`config/*.php`, with `.env`) and nothing more: the server, the workers and the
container are made by `self::serve()` in the master and by `self::work()` in a worker, so loading the file
costs little and the same file serves both roles. Routes files and worker handlers are closures whose first
parameter is given (the `Routes`, the `HandlerRegistry`); their other parameters come from the container,
by type, which holds the settings, the logger, the server, the supervisor and the application's own services.
A `ServerLimits` among the services (`withServices([ServerLimits::class => new ServerLimits(...)])`) sets the
server's limits.

### App::__construct()

```php
public function __construct(
    public readonly string $basePath,
    public readonly Raphp\Core\App\Settings $settings,
    private readonly array $routes = [],
    private readonly array $workers = [],
    private readonly array $services = [],
    private readonly array $commands = [],
    private readonly ?string $healthPath = NULL,
    private readonly ?string $metricsPath = NULL,
    public readonly ?Raphp\Database\DatabaseConfig $database = NULL,
    private readonly ?Closure $schedule = NULL,
)
```

- `@param` list<string> $routes routes files, relative to the base path
- `@param` array<string, AppWorker> $workers by name
- `@param` array<string, mixed> $services container definitions
- `@param` array<string, array{string, Closure(self, list<string>): int}> $commands by name: summary, run
- `@param` DatabaseConfig|null $database the database of `AppBuilder::withDatabase()`; null: none
- `@param` (Closure(Schedule, mixed...): void)|null $schedule the schedule of `AppBuilder::withSchedule()`

### App::configure()

```php
public static function configure(string $basePath): Raphp\Core\App\AppBuilder
```

### App::commands()

```php
public function commands(): array
```

- `@return` array<string, array{string, Closure(self, list<string>): int}> the application's own commands

### App::serve()

```php
public function serve(string $listen, ?Closure $started = NULL, ?Psr\Log\LoggerInterface $logger = NULL): int
```

Runs the master: starts the workers, serves the routes on `$listen` until stopped (Ctrl-C, SIGTERM, or
`$started` stopping the kernel), and returns the exit code. Workers are started as this same program again (the
single executable, the phar, or PHP with the script that is running: the `raphp` launcher).

- `@param` Closure(string, Kernel, ContainerInterface): void|null $started called once the server listens, with its address; without it, the master prints the address and waits for a stop

### App::routeTable()

```php
public function routeTable(): array
```

The routes the application serves, as `raphp routes` lists them (plan P11.8): its routes files are run as for
`self::serve()`, with nothing started.

- `@return` list<array{method: string, pattern: string, name: ?string}>

### App::scheduleTable()

```php
public function scheduleTable(): array
```

The scheduled tasks, as `raphp schedule` lists them (plan P11.9), with the next time each runs.

- `@return` list<array{name: string, cron: string, timezone: string, next: string}>
- `@throws` AppException when the application has no schedule

### App::migrations()

```php
public function migrations(): Raphp\Database\Migrations
```

The migrations of the application's database (plan P11.8), from the folder the setting `database.migrations`
names (DB_MIGRATIONS in the template), relative to the application or absolute; `database/migrations/` without
the setting.

- `@throws` AppException when the application has no database
- `@throws` InvalidConfigException when `database.migrations` is not a path

### App::work()

```php
public function work(Raphp\Worker\WorkerArguments $arguments, ?Psr\Log\LoggerInterface $logger = NULL): int
```

Runs one worker of this application, as the supervisor started it; returns the exit code.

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
