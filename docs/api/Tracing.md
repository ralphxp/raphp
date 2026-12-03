# `Raphp\Tracing`

Generated from the code; do not edit by hand ([index](README.md)).

## Span

`final class Raphp\Tracing\Span`

A span being recorded (plan P9.7): given to the work of `Tracer::span()`, which may add attributes to it.

### Span::set()

```php
public function set(string $key, string|int|float|bool|null $value): void
```

Adds a value to the span's log line, such as a status code or a row count.

### Span::attributes()

```php
public function attributes(): array
```

- `@return` array<string, scalar|null>

## Trace

`final class Raphp\Tracing\Trace`

The trace context of the running fiber (plan P9.7). Each request, and each call a worker serves, runs in its own
fiber with its own context; log lines and calls to workers made in that fiber carry it.

A fiber started with `async()` does not inherit the context: wrap its closure with `self::wrap()`.

### Trace::current()

```php
public static function current(): ?Raphp\Tracing\TraceContext
```

The context of the running fiber, or null outside any trace.

### Trace::run()

```php
public static function run(?Raphp\Tracing\TraceContext $context, Closure $work): mixed
```

Runs `$work` with `$context` as the current context, and puts the previous one back after.

- `@template` T
- `@param` Closure(): T $work
- `@return` T

### Trace::wrap()

```php
public static function wrap(Closure $work): Closure
```

A closure that runs `$work` in the current context, wherever it is called: for `async()`.

```php
async(Trace::wrap(fn() => $supervisor->call('reports', 'build')));
```

- `@template` T
- `@param` Closure(): T $work
- `@return` Closure(): T

## TraceContext

`final readonly class Raphp\Tracing\TraceContext`

Where a piece of work stands in a trace (plan P9.7): the trace it belongs to (one per request, also the request id),
its own span, and the span that started it. Immutable; `self::child()` gives the context of a part.

Constants:

- `TRACE_ID_PATTERN = '/\\A[A-Za-z0-9_.-]{1,64}\\z/'`: A trace id: what log lines may carry, as in the IPC envelope's `trace` field.

### TraceContext::__construct()

```php
public function __construct(public string $traceId, public string $spanId, public ?string $parentSpanId = NULL)
```

- `@throws` InvalidArgumentException when an id does not have its form

### TraceContext::start()

```php
public static function start(?string $traceId = NULL): Raphp\Tracing\TraceContext
```

A new trace: a random 32-digit trace id (as W3C Trace Context has it) and its first span.

### TraceContext::child()

```php
public function child(): Raphp\Tracing\TraceContext
```

The context of a part of this work: the same trace, a new span whose parent is this one.

### TraceContext::toWire()

```php
public function toWire(): string
```

What another process needs to continue the trace: `<trace id>.<span id>`, or the trace id alone when both would
not fit in 64 characters. It is what Raphp sends in the IPC envelope's `trace` field.

### TraceContext::continueWire()

```php
public static function continueWire(string $wire): ?Raphp\Tracing\TraceContext
```

The context of work that continues a trace received from another process (a child of the sender's span). A value
that is only a trace id (as older peers send) starts a span without a parent; null when the value is not a
valid trace id at all.

### TraceContext::continueTraceparent()

```php
public static function continueTraceparent(string $header): ?Raphp\Tracing\TraceContext
```

The context of work that continues a W3C `traceparent` header (`00-<32 hex>-<16 hex>-<2 hex>`), or null when the
header is not one.

### TraceContext::traceparent()

```php
public function traceparent(): ?string
```

This context as a W3C `traceparent` header for an outgoing request, or null when the trace id is not 32 hex digits.

## TraceProcessor

`final readonly class Raphp\Tracing\TraceProcessor` implements `Monolog\Processor\ProcessorInterface`

Adds the current `trace` and `span` ids to every log record written inside a trace (plan P9.7), unless the record
names them itself. `\Raphp\Core\Logging\LoggerFactory` adds it to the loggers it makes.

### TraceProcessor::__invoke()

```php
public function __invoke(Monolog\LogRecord $record): Monolog\LogRecord
```

## Tracer

`final readonly class Raphp\Tracing\Tracer`

Records spans (plan P9.7): a named, timed part of the work, written to the log as one line when it ends.

```php
$rows = $tracer->span('db.query', function (Span $span) use ($db) {
    $rows = $db->query('...');
    $span->set('rows', count($rows));
    return $rows;
});
// [..] raphp.INFO: span db.query {"trace":"4bf9...","span":"00f0...","parent":"a3ce...","ms":3.214,"status":"ok","rows":12}
```

A span inside a trace is a child of the current span; outside any trace it starts a new trace.

### Tracer::__construct()

```php
public function __construct(private Psr\Log\LoggerInterface $logger, private string $level = \Psr\Log\LogLevel::INFO)
```

### Tracer::span()

```php
public function span(string $name, Closure $work, ?Raphp\Tracing\TraceContext $context = NULL): mixed
```

Runs `$work` as a span and logs the span when it ends: its time, and `ok` or `error` (the exception is thrown on).

- `@template` T
- `@param` Closure(Span): T $work
- `@param` TraceContext|null $context the span's own context, for a span that continues a trace from elsewhere (as a request with a trusted header); by default a child of the current one
- `@return` T
