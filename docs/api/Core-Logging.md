# `Raphp\Core\Logging`

Generated from the code; do not edit by hand ([index](README.md)).

## LineLogFormatter

`final class Raphp\Core\Logging\LineLogFormatter`

Raphp's log line (FRAMEWORK 5.9): `[2026-12-04T10:00:00.123+00:00] channel.LEVEL: message {"context":"as JSON"}`,
one line per record (line breaks become spaces), the context left out when empty. An exception in the context is
written `[object] (Class(code: N): message at file:line)`, and those it wraps after it. The same lines Monolog
wrote with this setting, which Raphp used before P10.8.

### LineLogFormatter::format()

```php
public function format(Raphp\Core\Logging\LogRecord $record): string
```

## LogHandler

`interface Raphp\Core\Logging\LogHandler`

Where log records go: a stream, memory, nowhere.

### LogHandler::isHandling()

```php
abstract public function isHandling(Raphp\Core\Logging\LogLevel $level): bool
```

### LogHandler::handle()

```php
abstract public function handle(Raphp\Core\Logging\LogRecord $record): void
```

## LogLevel

`enum Raphp\Core\Logging\LogLevel`: `string`

The eight PSR-3 severity levels, most severe first.

Config holds one of these instead of a string, so an invalid level cannot exist once a
Config has been built. The backing values are the PSR-3 level names.

Cases:

- `Emergency = 'emergency'`
- `Alert = 'alert'`
- `Critical = 'critical'`
- `Error = 'error'`
- `Warning = 'warning'`
- `Notice = 'notice'`
- `Info = 'info'`
- `Debug = 'debug'`

### LogLevel::severity()

```php
public function severity(): int
```

How severe: debug is 100, emergency 600 (RFC 5424's order, the numbers Monolog used).

### LogLevel::name()

```php
public function name(): string
```

The name in log lines: `ERROR`, `INFO`.

### LogLevel::isAtLeast()

```php
public function isAtLeast(Raphp\Core\Logging\LogLevel $level): bool
```

### LogLevel::fromName()

```php
public static function fromName(string $name): ?Raphp\Core\Logging\LogLevel
```

Looks a level up by name, ignoring case. Returns null for anything that is not a level.

## LogRecord

`final readonly class Raphp\Core\Logging\LogRecord`

One log line before it is written: when, which channel, how severe, the message, its context.

### LogRecord::__construct()

```php
public function __construct(
    public DateTimeImmutable $datetime,
    public string $channel,
    public Raphp\Core\Logging\LogLevel $level,
    public string $message,
    public array $context = [],
    public array $extra = [],
)
```

- `@param` array<string, mixed> $context
- `@param` array<string, mixed> $extra what processors add

### LogRecord::with()

```php
public function with(?array $context = NULL, ?string $message = NULL): Raphp\Core\Logging\LogRecord
```

- `@param` ?array<string, mixed> $context

## Logger

`final class Raphp\Core\Logging\Logger` extends `Psr\Log\AbstractLogger`

Raphp's PSR-3 logger (plan P10.8, in place of Monolog): a channel, handlers, and processors that may add to each
record (the trace ids: `\Raphp\Tracing\TraceProcessor`). Times are in UTC, from the clock given.

### Logger::__construct()

```php
public function __construct(
    private readonly string $channel,
    private readonly array $handlers = [],
    private readonly array $processors = [],
    private readonly ?Psr\Clock\ClockInterface $clock = NULL,
)
```

- `@param` list<LogHandler> $handlers
- `@param` list<Closure(LogRecord): LogRecord|callable(LogRecord): LogRecord> $processors

### Logger::getName()

```php
public function getName(): string
```

### Logger::getHandlers()

```php
public function getHandlers(): array
```

- `@return` list<LogHandler>

### Logger::withHandlers()

```php
public function withHandlers(array $handlers): Raphp\Core\Logging\Logger
```

The same channel, processors and clock with other handlers.

- `@param` list<LogHandler> $handlers

### Logger::withName()

```php
public function withName(string $channel): Raphp\Core\Logging\Logger
```

The same handlers and processors under another channel name.

### Logger::log()

```php
public function log($level, Stringable|string $message, array $context = []): void
```

- `@param` mixed $level a PSR-3 level ('error', `Psr\Log\LogLevel::ERROR`) or a `LogLevel`
- `@param` array<array-key, mixed> $context
- `@throws` InvalidArgumentException when the level is not one of the eight

## LoggerFactory

`final class Raphp\Core\Logging\LoggerFactory`

Builds the PSR-3 logger (Raphp's own `Logger` since P10.8; FRAMEWORK 4.9).

It writes one line per record to stderr by default. A worker's stderr is captured by
the master, which aggregates it with the worker's name (FRAMEWORK 14). Timestamps are in
UTC, and when a PSR-20 clock is given it supplies the time, so a test that controls the
clock also controls the log. Inside a trace, each record carries the `trace` and `span` ids
(`TraceProcessor`).

### LoggerFactory::create()

```php
public function create(
    Raphp\Core\Logging\LogLevel $level,
    mixed $stream = 'php://stderr',
    string $channel = 'raphp',
    ?Psr\Clock\ClockInterface $clock = NULL,
): Psr\Log\LoggerInterface
```

- `@param` resource|string $stream a stream resource or a stream URL such as "php://stderr"

## MemoryHandler

`final class Raphp\Core\Logging\MemoryHandler` implements `Raphp\Core\Logging\LogHandler`

Keeps log records in memory, for tests: `getRecords()`, and the questions Monolog's TestHandler answered
(`hasErrorRecords()`, `hasErrorThatContains('...')`, and so for each level).

### MemoryHandler::__construct()

```php
public function __construct(private readonly Raphp\Core\Logging\LogLevel $level = \Raphp\Core\Logging\LogLevel::Debug)
```

### MemoryHandler::isHandling()

```php
public function isHandling(Raphp\Core\Logging\LogLevel $level): bool
```

### MemoryHandler::handle()

```php
public function handle(Raphp\Core\Logging\LogRecord $record): void
```

### MemoryHandler::getRecords()

```php
public function getRecords(): array
```

- `@return` list<LogRecord>

### MemoryHandler::clear()

```php
public function clear(): void
```

### MemoryHandler::hasRecords()

```php
public function hasRecords(Raphp\Core\Logging\LogLevel $level): bool
```

### MemoryHandler::hasRecordThatContains()

```php
public function hasRecordThatContains(string $text, Raphp\Core\Logging\LogLevel $level): bool
```

### MemoryHandler::hasRecordThatPasses()

```php
public function hasRecordThatPasses(callable $test, Raphp\Core\Logging\LogLevel $level): bool
```

- `@param` callable(LogRecord): bool $test

### MemoryHandler::hasErrorThatPasses()

```php
public function hasErrorThatPasses(callable $test): bool
```

- `@param` callable(LogRecord): bool $test

### MemoryHandler::hasWarningThatPasses()

```php
public function hasWarningThatPasses(callable $test): bool
```

- `@param` callable(LogRecord): bool $test

### MemoryHandler::hasErrorRecords()

```php
public function hasErrorRecords(): bool
```

### MemoryHandler::hasWarningRecords()

```php
public function hasWarningRecords(): bool
```

### MemoryHandler::hasInfoRecords()

```php
public function hasInfoRecords(): bool
```

### MemoryHandler::hasDebugRecords()

```php
public function hasDebugRecords(): bool
```

### MemoryHandler::hasErrorThatContains()

```php
public function hasErrorThatContains(string $text): bool
```

### MemoryHandler::hasWarningThatContains()

```php
public function hasWarningThatContains(string $text): bool
```

### MemoryHandler::hasInfoThatContains()

```php
public function hasInfoThatContains(string $text): bool
```

### MemoryHandler::hasDebugThatContains()

```php
public function hasDebugThatContains(string $text): bool
```

### MemoryHandler::hasCriticalThatContains()

```php
public function hasCriticalThatContains(string $text): bool
```

### MemoryHandler::hasNoticeThatContains()

```php
public function hasNoticeThatContains(string $text): bool
```

## NullHandler

`final class Raphp\Core\Logging\NullHandler` implements `Raphp\Core\Logging\LogHandler`

Takes every record and keeps none.

### NullHandler::isHandling()

```php
public function isHandling(Raphp\Core\Logging\LogLevel $level): bool
```

### NullHandler::handle()

```php
public function handle(Raphp\Core\Logging\LogRecord $record): void
```

## StreamHandler

`final class Raphp\Core\Logging\StreamHandler` implements `Raphp\Core\Logging\LogHandler`

Writes log lines to a stream (`php://stderr` by default), from a level up.

### StreamHandler::__construct()

```php
public function __construct(
    private readonly mixed $target = 'php://stderr',
    private readonly Raphp\Core\Logging\LogLevel $level = \Raphp\Core\Logging\LogLevel::Debug,
    private readonly Raphp\Core\Logging\LineLogFormatter $formatter = new \Raphp\Core\Logging\LineLogFormatter(),
)
```

- `@param` resource|string $target a stream resource, or a stream URL opened at the first line

### StreamHandler::getLevel()

```php
public function getLevel(): Raphp\Core\Logging\LogLevel
```

### StreamHandler::isHandling()

```php
public function isHandling(Raphp\Core\Logging\LogLevel $level): bool
```

### StreamHandler::handle()

```php
public function handle(Raphp\Core\Logging\LogRecord $record): void
```
