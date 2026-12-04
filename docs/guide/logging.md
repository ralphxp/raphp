# Logging

Raphp logs through a standard PSR-3 logger (its own, `Raphp\Core\Logging\Logger`), one line per record, to stderr. This page shows how to make one,
what the lines look like, and how a worker's logs reach the master's.

## Creating a logger

```php
<?php

declare(strict_types=1);

use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;

require __DIR__ . '/../../vendor/autoload.php';

$level = LogLevel::fromName((string) getenv('RAPHP_LOG_LEVEL')) ?? LogLevel::Info;
$logger = (new LoggerFactory())->create($level, channel: 'shop');

$logger->debug('cache miss', ['key' => 'cart:42']);
$logger->info('order placed', ['order' => 1001, 'total' => 19.90]);
$logger->warning('payment slow');
$logger->error('payment failed', ['exception' => new RuntimeException('card declined')]);
```

Run as is, it writes to stderr:

```
[2026-12-02T17:44:43.076+00:00] shop.INFO: order placed {"order":1001,"total":19.9}
[2026-12-02T17:44:43.076+00:00] shop.WARNING: payment slow
[2026-12-02T17:44:43.076+00:00] shop.ERROR: payment failed {"exception":"[object] (RuntimeException(code: 0): card declined at /app/shop.php:16)"}
```

The `debug` line is missing: the level is `info`. With `RAPHP_LOG_LEVEL=debug` it appears too.

`create()` takes:

| Argument | Default | What |
|---|---|---|
| `$level` | (required) | the lowest level written, a `LogLevel` |
| `$stream` | `'php://stderr'` | where lines go: a stream URL (`'php://stdout'`, a file path) or an open resource |
| `$channel` | `'raphp'` | the name at the start of each line |
| `$clock` | `null` | a PSR-20 clock for the timestamps; see [time](time.md) |

The logger is a `Psr\Log\LoggerInterface`. Pass it to the classes that need it: `HttpServer`, `Kernel`,
`Supervisor`, your own services. If you use the [container](container.md), it builds one for you.

## Levels

`LogLevel` has the eight PSR-3 levels, most severe first: `Emergency`, `Alert`, `Critical`, `Error`, `Warning`,
`Notice`, `Info`, `Debug`. A logger writes its level and everything more severe.

`LogLevel::fromName('WARNING')` finds a level by name, ignoring case, and returns `null` for anything else.

### Setting the level with `RAPHP_LOG_LEVEL`

`LoggerFactory` does not read the environment; you pass the level. Two ways to honour `RAPHP_LOG_LEVEL`:

- read it yourself with `LogLevel::fromName()`, as above;
- load the configuration with `ConfigLoader`: it reads `RAPHP_LOG_LEVEL` (default `info`), refuses a value that is
  not a level, and puts it in `$config->logLevel`. See [configuration](configuration.md).

Workers inherit the master's environment, so one `RAPHP_LOG_LEVEL` sets both, as long as both read it.

## Channels

The channel names the part of the program that wrote the line. Make one logger per channel:

```php
$audit = (new LoggerFactory())->create(LogLevel::Info, 'php://stdout', channel: 'audit');
$audit->notice('user signed in', ['user' => 'ana']);
// [2026-12-02T17:44:43.076+00:00] audit.NOTICE: user signed in {"user":"ana"}
```

The examples use the role as the channel: `master` in the master, the worker's name (`--name`) in a worker.

## The line format

```
[time] channel.LEVEL: message {context as JSON}
```

- The time is UTC, with milliseconds: `2026-12-02T17:44:43.076+00:00`.
- The context is left out when it is empty; the line then ends after the message.
- A line break inside a message is replaced by a space, so one record is always one line.
- An exception in the context under the key `exception` is written with its class, message, file and line.

> **Note:** PSR-3 placeholders are **not** replaced. `$logger->info('Hello {name}', ['name' => 'Ana'])` writes
> `Hello {name} {"name":"Ana"}`. Put values in the context, and keep the message a fixed text: it is easier to search
> for.

## Context

Pass details as the context array, not inside the message:

```php
$this->logger->warning("{$method} failed: {$error->getMessage()}", ['code' => $error->wireCode()]);
```

(from `examples/http-server/src/Api.php`). Keep context values small and never log secrets (passwords, tokens,
full request bodies).

Inside a request traced by `RequestTracing`, each line also carries `trace` and `span`: see [Tracing](tracing.md).

## Logs from workers

A worker is a separate process. Its logger writes to its own stderr, and the master reads that pipe all the time and
logs **each line again** through the master's logger, as a `worker output` record:

```
[2026-12-02T17:43:15.299+00:00] master.WARNING: worker output {"worker":"primes","stream":"stderr","line":"[2026-12-02T17:43:15.299+00:00] primes.INFO: the worker ends: its master closed the connection {\"worker\":\"primes\"}"}
```

- Lines from a worker's **stderr** (its logs, PHP warnings) are logged at `warning` level.
- Lines from a worker's **stdout** (`echo`, `print`) are logged at `info` level.
- The context names the worker and the stream; `line` is the worker's own line, cut at 8 KiB.

The line above is printed on every normal shutdown and is **not an error**: it is the worker's own `INFO` goodbye
("the worker ends: its master closed the connection"), relogged at `warning` because it came from stderr.

> **Warning:** The master does not read the level inside the worker's line. A worker's `INFO` record shows up as a
> master `WARNING`, and if the master's level is `error` or higher, all worker output is dropped. Filter on the
> `worker output` message and the `line` field if you need the worker's own level.

Workers are covered in [workers](workers.md).

## Logs from the HTTP server

The HTTP server logs through the logger you give it. At `info` level you also see Amp's own start-up lines
(`Started server`, `Listening on http://127.0.0.1:8080/`, and some `NOTICE` lines about limits). Use `warning` to see
only problems: failed handlers, refused connections, TLS failures.

## See also

- [Error handling](errors.md), [configuration](configuration.md).
- [`Raphp\Core\Logging`](../api/Core-Logging.md) in the API reference.

## In tests

`MemoryHandler` keeps records instead of writing them, and answers the usual questions:

```php
$logs = new MemoryHandler();
$logger = new Logger('test', [$logs]);
// ... run the code under test with $logger ...
self::assertTrue($logs->hasErrorThatContains('payment failed'));
self::assertSame(1001, $logs->getRecords()[0]->context['order']);
```

`hasErrorRecords()`, `hasWarningThatContains()`, `hasErrorThatPasses(fn(LogRecord $r): bool => ...)` and so on, one
for each level. A `Logger` takes a channel name, its handlers (`StreamHandler`, `MemoryHandler`, `NullHandler`, or your
own `LogHandler`) and processors, functions that take a `LogRecord` and return it, changed or not.
