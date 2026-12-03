# Defining Workers

A worker is a separate PHP process that does long or risky work for your application. You write a class with
`#[RpcMethod]` methods, start it from a small entry script, and register it in the master. This page shows the three
pieces. How the master and its workers fit together is explained in [masters and workers](masters-and-workers.md).

## A complete example

One file can play both roles. The supervisor starts a worker by running the same program again with
`--role=worker --name=<name> --parent-pid=<pid>` added, so the script checks which role it has first:

```php
<?php

declare(strict_types=1);

use DI\ContainerBuilder;
use Raphp\Core\Kernel;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Rpc\Attribute\RpcMethod;
use Raphp\Rpc\AttributeHandlers;
use Raphp\Rpc\MethodCatalog;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;
use Raphp\Worker\WorkerArguments;
use Raphp\Worker\WorkerRuntime;

require __DIR__ . '/../../vendor/autoload.php';

final class MathService
{
    #[RpcMethod('math.add')]
    public function add(int $a, int $b): int
    {
        return $a + $b;
    }
}

// Worker role: the supervisor started this same file again with --role=worker.
if (WorkerArguments::isWorker($argv)) {
    $arguments = WorkerArguments::parse($argv);
    $logger = (new LoggerFactory())->create(LogLevel::Info, channel: $arguments->name);
    $container = (new ContainerBuilder())->useAttributes(false)->build();
    $handlers = (new AttributeHandlers($container))->build(MethodCatalog::fromClasses([MathService::class]));

    exit((new WorkerRuntime($logger))->run($arguments, $handlers));
}

// Master role.
$logger = (new LoggerFactory())->create(LogLevel::Info, channel: 'master');
$supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), $logger), $logger);
$phar = Phar::running(false); // non-empty when this runs packed (see Deployment)
$supervisor->register(new WorkerDefinition('math', (new SelfCommand())->resolve($phar !== '' ? $phar : __FILE__)));

$kernel = new Kernel($logger);
$kernel->onShutdown(static fn() => $supervisor->stop(), 'workers');

exit($kernel->run(static function () use ($supervisor): void {
    $supervisor->start();
    $supervisor->awaitReady('math');

    echo $supervisor->call('math', 'math.add', ['a' => 2, 'b' => 3]), "\n";
}));
```

Save it as `apps/math/main.php` and run `php apps/math/main.php` from the repository root. It prints `5` and exits
with 0. The log on stderr shows the worker start, become ready, drain and exit:

```
master.INFO: worker event {"type":"ready","worker":"math","pid":441344,"detail":"","delay":null}
master.INFO: worker event {"type":"draining","worker":"math","pid":441344,"detail":"stopping","delay":null}
master.WARNING: worker output {"worker":"math","stream":"stderr","line":"[...] math.INFO: the worker ends: its master closed the connection {\"worker\":\"math\"}"}
master.INFO: worker event {"type":"exited","worker":"math","pid":441344,"detail":"","delay":null}
```

The `WARNING` line is not an error. A worker logs to its own stderr, and the master logs every line it reads there
at `warning` level, whatever the worker's own level was. Here it is the worker's `INFO` goodbye on a normal stop.
[Logging](logging.md#logs-from-workers) says how to filter these lines.

`examples/headless-worker` is the same thing split into two files (`main.php` and `worker.php`), with progress,
cancellation and a crash. Try `php examples/headless-worker/main.php demo`. It registers `worker.php` directly,
which works only from the repository; it is not meant to be packed.

## Writing the worker class

An RPC method is a public, non-static method with `#[RpcMethod('name')]`. From `examples/headless-worker`:

```php
use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Rpc\Attribute\RpcMethod;
use Raphp\Rpc\ProgressReporter;
use function Raphp\Async\delay;

#[RpcMethod('report.build')]
public function build(int $steps = 20, int $stepMilliseconds = 150, ?ProgressReporter $progress = null, ?Cancellation $cancellation = null): array
{
    for ($step = 1; $step <= $steps; $step++) {
        try {
            delay($stepMilliseconds / 1000, true, $cancellation); // stands in for real work
        } catch (CancelledException $exception) {
            $this->logger->notice("report.build was cancelled during step {$step} of {$steps}; stopping");

            throw $exception;
        }

        $progress?->report(['step' => $step, 'of' => $steps]);
    }

    return ['steps' => $steps, 'pid' => posix_getpid()];
}
```

The name is what the master calls. A dotted name (`report.build`) keeps services apart. Mistakes are found when the
worker starts, as a `LogicException`: the same name twice, an attribute on a private or static method, an invalid
name, or a parameter type that cannot be filled.

Each call runs in its own fiber, so one worker handles several calls at once (up to 256 by default). Two calls can
interleave wherever one of them waits. Guard any state your service shares between calls.

> **Warning:** keep the worker's event loop free. The master pings a worker after 2 seconds of silence and gives up
> after three silent intervals. A method that blocks the whole process, such as `sleep(9)`, fails after about
> 7 seconds with `E_WORKER_CRASHED` and the worker is restarted. Long loops should call `delay(0, true, $cancellation)`
> now and then. See [the event loop](event-loop.md).

### Parameters

Parameters are filled from the call's `params` **by name**:

- Allowed types: `int`, `float`, `string`, `bool`, `array`, `mixed`, `Raphp\Rpc\Blob`, a union of these, or a
  nullable one. A parameter without a type counts as `mixed`.
- Nothing is converted. `"3"` is not an `int`. An integer is accepted for a `float`.
- A parameter with a default may be left out. Any other is required.
- A key in `params` that no parameter has is an error, so a typo does not pass silently.
- Three types are given by the framework, not by the caller: `Raphp\Async\Cancellation`, `Raphp\Rpc\ProgressReporter` and
  `Raphp\Rpc\RpcRequest` (the raw request).
- Objects, enums, intersection types, variadic and by-reference parameters are refused at start.

A call that does not fit fails with `E_INVALID_PARAMS` before the method runs. The error's `data` names the parameter,
for example `{"param":"to"}`.

### Return values

The result travels as JSON. Return scalars, `null` and arrays. An object is sent as its public properties and arrives
as an array. A string that is not valid UTF-8 cannot be sent: the call fails with `E_INTERNAL` ("the result could not
be encoded"). A result over 8 MiB fails with `E_PAYLOAD_TOO_LARGE` (see [limits](large-payloads.md)).

### Errors from your method

Throw a `Raphp\Error\ApplicationException` with your own code. It must start with `E_APP_`. The caller gets the same
code, message and data. From `examples/hello-gui/src/FilesService.php`:

```php
use Raphp\Error\ApplicationException;

throw new ApplicationException('E_APP_NOT_A_FOLDER', "not a folder that can be read: {$path}");
```

Any other exception reaches the caller as `E_INTERNAL` with the message `internal error`. The details are logged in
the worker and never sent. All the codes are listed in [calling workers](calling-workers.md#errors).

## The worker entry script

`examples/headless-worker/worker.php`:

```php
use DI\ContainerBuilder;
use Psr\Log\LoggerInterface;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Examples\HeadlessWorker\ReportService;
use Raphp\Rpc\AttributeHandlers;
use Raphp\Rpc\MethodCatalog;
use Raphp\Worker\WorkerArguments;
use Raphp\Worker\WorkerRuntime;

require __DIR__ . '/../../vendor/autoload.php';

try {
    $arguments = WorkerArguments::parse($argv ?? []);
} catch (InvalidArgumentException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");

    exit(2);
}

$logger = (new LoggerFactory())->create(LogLevel::Info, channel: $arguments->name);

$container = (new ContainerBuilder())
    ->useAttributes(false)
    ->addDefinitions([LoggerInterface::class => $logger])
    ->build();
$handlers = (new AttributeHandlers($container))->build(MethodCatalog::fromClasses([ReportService::class]));

exit((new WorkerRuntime($logger))->run($arguments, $handlers));
```

- [`WorkerArguments::parse()`](../api/Worker.md#workerargumentsparse) reads the worker's command line. It throws `InvalidArgumentException` with a
  printable message when someone runs the script by hand.
- `MethodCatalog::fromClasses([...])` reads the `#[RpcMethod]` attributes of the classes you list.
- `AttributeHandlers` takes each service from a PSR-11 container, once, at start. Any PSR-11 container works; see
  [the container](container.md).
- [`WorkerRuntime::run()`](../api/Worker.md#workerruntimerun) connects to the master and serves calls until the master says goodbye or goes away. Pass its
  return value to `exit()`: 0 is an orderly end, anything else is a failure.

> **Note:** do not install a SIGTERM handler in a worker. The default action ends the process even when its loop is
> busy; a handler would not run then. The worker also ignores Ctrl-C on purpose: the master decides when it ends.

## Registering the worker in the master

The master registers **its own entry script** as the worker's command:

```php
use Raphp\Process\SelfCommand;
use Raphp\Supervisor\WorkerDefinition;

$phar = Phar::running(false); // non-empty when this runs packed
$supervisor->register(new WorkerDefinition('reports', (new SelfCommand())->resolve($phar !== '' ? $phar : __FILE__)));
```

The entry script then starts with the worker check and `require`s `worker.php` in a worker:

```php
if (WorkerArguments::isWorker($argv)) {
    require __DIR__ . '/worker.php'; // exits

    exit(1);
}
```

Registering `worker.php` itself (`resolve(__DIR__ . '/worker.php')`) works when you run from the repository, but not
once the application is packed: a phar or a single executable has only one way in. See
[Deployment](deployment.md#the-entry-serves-both-roles).

- The **name** starts with a letter and holds letters, digits, `_` and `-`, at most 64.
- The **command** is the program and its fixed arguments. `SelfCommand::resolve($script)` gives "this PHP binary,
  running this script" (`php main.php`, or `php app.phar` for a phar). In a single executable it gives the
  executable alone and ignores the script.
- Register every worker before `$supervisor->start()`. A name used twice, or a `register()` after `start()`, throws
  `LogicException`.

[`WorkerDefinition`](../api/Supervisor.md#workerdefinition) has more options: pool size, restarts, recycling and timeouts are in
[pools, restarts and recycling](worker-pools.md); connection limits in [limits and large payloads](large-payloads.md).
`environment` (added to the inherited environment) and `cwd` (the working directory) work as their names say.

## Passing extra arguments to a worker

Give `extraArguments` in the definition. They are added to the worker's command line, and `WorkerArguments` sorts
them out:

```php
$supervisor->register(new WorkerDefinition('w', $command, extraArguments: ['--mode=fast', '--verbose', 'extra']));

// in the worker
$arguments = WorkerArguments::parse($argv);
$arguments->options;     // ['mode' => 'fast', 'verbose' => '1']
$arguments->positional;  // ['extra']
```

A bare `--flag` has the value `"1"`. To use them in a service, put `$arguments` in the container
(`->addDefinitions([WorkerArguments::class => $arguments])`) and ask for it in the constructor.

Next: [calling workers](calling-workers.md).
