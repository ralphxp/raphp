# `Raphp\Core\Logging`

Generated from the code; do not edit by hand ([index](README.md)).

## LineLogFormatter

`final class Raphp\Core\Logging\LineLogFormatter` extends `Monolog\Formatter\LineFormatter`

One log record per line: `[time] channel.LEVEL: message {"context":"as json"}`.

Monolog's own line format leaves a trailing space when a record has no context. This
formatter removes it, so every line ends exactly where its content ends.

### LineLogFormatter::__construct()

```php
public function __construct()
```

### LineLogFormatter::format()

```php
public function format(Monolog\LogRecord $record): string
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

### LogLevel::fromName()

```php
public static function fromName(string $name): ?Raphp\Core\Logging\LogLevel
```

Looks a level up by name, ignoring case. Returns null for anything that is not a level.

## LoggerFactory

`final class Raphp\Core\Logging\LoggerFactory`

Builds the PSR-3 logger (Monolog, FRAMEWORK 4.9).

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
