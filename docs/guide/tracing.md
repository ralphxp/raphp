# Tracing

Give every request an id, and find all the log lines it caused: in the server, and in the workers it called. Time
the parts of the work with spans, written to the same log.

## A complete example

Add `RequestTracing` as the first middleware. Save this as `apps/reports/main.php`:

```php
<?php

declare(strict_types=1);

use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use DI\ContainerBuilder;
use Psr\Log\LoggerInterface;
use Raphp\Core\Kernel;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Http\HttpServer;
use Raphp\Http\RequestTracing;
use Raphp\Http\Router;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Rpc\Attribute\RpcMethod;
use Raphp\Rpc\AttributeHandlers;
use Raphp\Rpc\MethodCatalog;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;
use Raphp\Tracing\Span;
use Raphp\Tracing\Tracer;
use Raphp\Worker\WorkerArguments;
use Raphp\Worker\WorkerRuntime;

require __DIR__ . '/../../vendor/autoload.php';

final readonly class ReportService
{
    public function __construct(private LoggerInterface $logger) {}

    #[RpcMethod('reports.build')]
    public function build(int $year): string
    {
        $this->logger->info('building the report', ['year' => $year]);

        return "report {$year}";
    }
}

// Worker role.
if (WorkerArguments::isWorker($argv)) {
    $arguments = WorkerArguments::parse($argv);
    $logger = (new LoggerFactory())->create(LogLevel::Info, channel: $arguments->name);
    $container = (new ContainerBuilder())->addDefinitions([LoggerInterface::class => $logger])->build();
    $handlers = (new AttributeHandlers($container))->build(MethodCatalog::fromClasses([ReportService::class]));

    exit((new WorkerRuntime($logger))->run($arguments, $handlers));
}

// Master role.
$logger = (new LoggerFactory())->create(LogLevel::Info, channel: 'master');
$supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), $logger), $logger);
$supervisor->register(new WorkerDefinition('reports', (new SelfCommand())->resolve(__FILE__)));
$tracer = new Tracer($logger);

$server = new HttpServer($logger);
$server->addMiddleware(new RequestTracing($tracer));   // first: it covers everything after it
$server->route('GET', '/reports/{year}', static function (Request $request) use ($supervisor, $tracer, $logger): Response {
    $year = (int) Router::parameters($request)['year'];
    $logger->info('report asked for', ['year' => $year]);
    $report = $tracer->span('reports.build', static function (Span $span) use ($supervisor, $year): string {
        $span->set('year', $year);

        return $supervisor->call('reports', 'reports.build', ['year' => $year]);
    });

    return new Response(200, ['content-type' => 'text/plain'], $report . "\n");
});
$server->expose('127.0.0.1:8080');

$kernel = new Kernel($logger);
$kernel->onShutdown(static fn() => $supervisor->stop(), 'workers');
$server->attach($kernel);
exit($kernel->run(static function (Kernel $kernel) use ($supervisor, $server): void {
    $supervisor->start();
    $server->start();
    $kernel->awaitStop();
}));
```

`curl -i http://127.0.0.1:8080/reports/2026` answers `report 2026` with the request's id in a header:

```text
x-request-id: ae3e6f388907297b1359e56332cd9890
```

and the log shows that id on every line the request caused, the worker's included (shortened here):

```text
master.INFO: report asked for {"trace":"ae3e6f38...","span":"188b8468...","year":2026}
master.WARNING: worker output {"worker":"reports","stream":"stderr","line":"... reports.INFO: building the report {\"trace\":\"ae3e6f38...\",\"span\":\"0fc051d5...\",\"year\":2026}"}
master.INFO: span reports.build {"trace":"ae3e6f38...","span":"fcea8c39...","parent":"188b8468...","ms":8.231,"status":"ok","year":2026}
master.INFO: span http.request {"trace":"ae3e6f38...","span":"188b8468...","parent":null,"ms":8.405,"status":"ok","method":"GET","path":"/reports/2026","code":200}
```

Search the log for the id a user reports, and you have the whole request.

## Traces and spans

- A **trace** is one request and everything it causes. Its id is the request id: 32 hexadecimal digits.
- A **span** is a part of the work, with its own id and its parent's: `http.request` is the whole request,
  `reports.build` a part of it, and the worker's work a part of that.

Every log line written inside a trace carries `trace` and `span` in its context. That comes from the loggers
`LoggerFactory` makes; with a Monolog logger of your own, add `new TraceProcessor()` to its processors. A line that
sets `trace` in its own context keeps it.

## Requests

```php
$server->addMiddleware(new RequestTracing(new Tracer($logger)));
```

For each request, `RequestTracing`:

- starts a trace, or continues one from a trusted header (below);
- writes one `span http.request` line when the response is ready: method, path (without the query), status code and
  time;
- sends the id back in the `X-Request-Id` response header.

Add it before the other middleware, so their log lines are inside the trace. `RequestTracing::id()` gives the id
while a request is handled, for an error page or a support message.

### Behind a proxy

A load balancer or another service may already have given the request an id. Trust its headers with
`new RequestTracing($tracer, trustHeaders: true)`:

- a W3C `traceparent` header (`00-<32 hex>-<16 hex>-<2 hex>`) continues that trace, with its span as the parent;
- otherwise, an `X-Request-Id` of 1 to 64 characters from `A-Z a-z 0-9 _ . -` becomes the trace id.

Anything else is ignored and a new id is made.

> **Warning:** trust the headers only when a proxy you run sets or removes them on every request. Otherwise a client
> chooses its own id, and can mix its requests into someone else's trace.

## Workers

A call to a worker takes the trace with it, with no code on your side. The worker's handler runs as a child of the
caller's span, and its log lines carry the same trace id. The worker's lines reach the master's log as
`worker output` records ([Logging](logging.md#logs-from-workers)).

The trace travels in the `trace` field of the call message. A peer that knows nothing of spans still works: it sees
an id, as before.

## Spans of your own

```php
$tracer = new Tracer($logger);
$rows = $tracer->span('db.query', function (Span $span) use ($db): array {
    $rows = $db->select('...');
    $span->set('rows', count($rows));
    return $rows;
});
```

- `span()` runs the closure, returns what it returns, and writes one `span <name>` line when it ends, with `ms` and
  `status` (`ok`, or `error` and the exception's class; the exception is thrown on).
- `$span->set()` adds a value to the line: text, a number, a boolean or null.
- Inside a trace, the span is a child of the current one. Outside any trace (a background job, a command), it starts
  a new trace.
- Spans are written at `info`. `new Tracer($logger, LogLevel::DEBUG)` (Psr\Log\LogLevel) writes them lower.

## Fibers

The trace belongs to the fiber that handles the request. A fiber you start with `async()` does not inherit it; wrap
its closure:

```php
use Raphp\Tracing\Trace;

$future = async(Trace::wrap(fn() => $supervisor->call('reports', 'reports.build', ['year' => 2025])));
```

`Trace::current()` gives the current `TraceContext` (`traceId`, `spanId`, `parentSpanId`), or null outside a trace.
`Trace::run($context, $closure)` runs code in a context you choose, for example a job that carries a trace id from
the request that queued it.

## Limits

- Spans go to the log only. There is no export to an OpenTelemetry collector or a tracing service yet.
- Calls to other HTTP services do not send `traceparent` by themselves. Add it yourself:
  `$request->setHeader('traceparent', Trace::current()?->child()->traceparent())` when it is not null.
- Each span is a log line: in a hot loop, time the loop, not each turn.

## See also

- `examples/web-app`: a whole site with sign-up, login, forms with validation and CSRF, signed links, API tokens and traces
- [Logging](logging.md), [Middleware](middleware.md), [Calling workers](calling-workers.md)
- [`Tracer`](../api/Tracing.md#tracer) and [`RequestTracing`](../api/Http.md#requesttracing) in the API reference
