# Your First Application

This page builds a small program in three steps: a program that runs until you press Ctrl-C, then an HTTP route that answers JSON, then a slow computation moved into a worker process. Every step runs as shown.

You need a working copy first ([Installation](installation.md)). The application lives in a folder of its own inside the repository, `apps/hello/`, so that `require __DIR__ . '/../../vendor/autoload.php'` finds Composer's autoloader.

```sh
mkdir -p apps/hello
```

## Step 1: a program that runs and stops

Every Raphp program is run by a `Kernel`. You give `run()` a closure, your "main". The kernel runs it inside the event loop, turns Ctrl-C (SIGINT) and SIGTERM into an orderly stop, runs your shutdown hooks, and returns an exit code.

Save this as `apps/hello/main.php`:

```php
<?php

declare(strict_types=1);

use Raphp\Core\Kernel;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Revolt\EventLoop;

require __DIR__ . '/../../vendor/autoload.php';

$logger = (new LoggerFactory())->create(LogLevel::Info, channel: 'hello');
$kernel = new Kernel($logger);

$kernel->onShutdown(static function () use ($logger): void {
    $logger->info('goodbye');
}, 'goodbye');

exit($kernel->run(static function (Kernel $kernel) use ($logger): void {
    $logger->info('started; press Ctrl-C to stop');
    $timer = EventLoop::repeat(1.0, static fn() => $logger->info('tick'));

    $kernel->awaitStop();
    EventLoop::cancel($timer);
}));
```

Run it, wait two seconds, and press Ctrl-C:

```
$ php apps/hello/main.php
[2026-12-02T17:42:40.527+00:00] hello.INFO: started; press Ctrl-C to stop
[2026-12-02T17:42:41.528+00:00] hello.INFO: tick
[2026-12-02T17:42:42.528+00:00] hello.INFO: tick
^C[2026-12-02T17:42:42.919+00:00] hello.NOTICE: received SIGINT, shutting down
[2026-12-02T17:42:42.922+00:00] hello.INFO: goodbye
$ echo $?
130
```

- `$kernel->awaitStop()` suspends main until a stop is asked for. Without it, main would return at once and the program would end.
- Logs go to stderr, one line per record, with times in UTC.
- 130 is the exit code for "stopped by SIGINT". [Application Lifecycle](lifecycle.md) lists them all.

## Step 2: an HTTP route that answers JSON

Replace `main.php` with this. It adds an `HttpServer` with one route.

```php
<?php

declare(strict_types=1);

use Amp\Http\HttpStatus;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Core\Kernel;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Http\HttpServer;
use Raphp\Http\Router;

require __DIR__ . '/../../vendor/autoload.php';

$logger = (new LoggerFactory())->create(LogLevel::Info, channel: 'hello');
$kernel = new Kernel($logger);

$server = new HttpServer($logger);
$server->route('GET', '/hello/{name}', static function (Request $request): Response {
    $name = Router::parameters($request)['name'];

    return new Response(
        HttpStatus::OK,
        ['content-type' => 'application/json'],
        json_encode(['message' => "hello, {$name}"], JSON_THROW_ON_ERROR),
    );
});
$server->expose('127.0.0.1:8080');
$server->attach($kernel); // the server stops when the kernel shuts down

exit($kernel->run(static function (Kernel $kernel) use ($server): void {
    $server->start();
    echo 'listening on http://', $server->addresses()[0], "\n";

    $kernel->awaitStop();
}));
```

Start it, and call it from a second terminal:

```
$ php apps/hello/main.php 2>/dev/null
listening on http://127.0.0.1:8080
```

```
$ curl -i http://127.0.0.1:8080/hello/ana
HTTP/1.1 200 OK
content-type: application/json
...

{"message":"hello, ana"}
$ curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8080/nowhere
404
```

The handler gets Amp's `Request` and returns Amp's `Response`. `{name}` in the pattern is a route parameter. [Routing](routing.md) and [Responses](responses.md) cover the rest.

## Step 3: move slow work into a worker

Counting the primes below ten million takes about half a second of CPU. Done inside a handler, it would freeze the whole server for that time: one process, one event loop. So it goes to a **worker**, a separate PHP process that the master starts and supervises.

The same file plays both roles. The supervisor starts the worker by running this file again with `--role=worker`, so the file checks that first. Replace `main.php` with:

```php
<?php

declare(strict_types=1);

use Raphp\Async\Cancellation;
use Amp\Http\HttpStatus;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use DI\ContainerBuilder;
use Raphp\Core\Kernel;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Error\RpcException;
use Raphp\Http\HttpServer;
use Raphp\Http\Router;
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

use function Raphp\Async\delay;

require __DIR__ . '/../../vendor/autoload.php';

// The slow work. It runs in the worker process.
final class PrimeService
{
    #[RpcMethod('primes.count')]
    public function count(int $limit, ?Cancellation $cancellation = null): array
    {
        $sieve = str_repeat("\1", $limit + 1);
        $sieve[0] = $sieve[1] = "\0";
        for ($i = 2; $i * $i <= $limit; $i++) {
            if ($sieve[$i] === "\1") {
                for ($multiple = $i * $i; $multiple <= $limit; $multiple += $i) {
                    $sieve[$multiple] = "\0";
                }
            }
            delay(0, true, $cancellation); // give the worker's event loop a turn
        }

        return ['limit' => $limit, 'primes' => substr_count($sieve, "\1"), 'worker' => posix_getpid()];
    }
}

// Worker role: the supervisor runs this same file again with --role=worker.
if (WorkerArguments::isWorker($argv)) {
    $arguments = WorkerArguments::parse($argv);
    $logger = (new LoggerFactory())->create(LogLevel::Info, channel: $arguments->name);
    $container = (new ContainerBuilder())->useAttributes(false)->build();
    $handlers = (new AttributeHandlers($container))->build(MethodCatalog::fromClasses([PrimeService::class]));

    exit((new WorkerRuntime($logger))->run($arguments, $handlers));
}

// Master role.
function json(int $status, mixed $data): Response
{
    return new Response($status, ['content-type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
}

$logger = (new LoggerFactory())->create(LogLevel::Info, channel: 'hello');
$kernel = new Kernel($logger);

$supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), $logger), $logger);
$phar = Phar::running(false); // non-empty when this runs packed (see Deployment)
$supervisor->register(new WorkerDefinition('primes', (new SelfCommand())->resolve($phar !== '' ? $phar : __FILE__)));
$kernel->onShutdown(static fn() => $supervisor->stop(), 'workers');

$server = new HttpServer($logger);
$server->route('GET', '/hello/{name}', static function (Request $request): Response {
    $name = Router::parameters($request)['name'];

    return json(HttpStatus::OK, ['message' => "hello, {$name}"]);
});
$server->route('GET', '/primes/{limit}', static function (Request $request) use ($supervisor): Response {
    $limit = filter_var(Router::parameters($request)['limit'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 2, 'max_range' => 10_000_000]]);
    if ($limit === false) {
        return json(HttpStatus::UNPROCESSABLE_ENTITY, ['error' => 'limit must be a number from 2 to 10000000']);
    }

    try {
        return json(HttpStatus::OK, $supervisor->call('primes', 'primes.count', ['limit' => $limit], timeout: 30.0));
    } catch (RpcException $error) {
        return json(HttpStatus::SERVICE_UNAVAILABLE, ['error' => $error->getMessage()]);
    }
});
$server->expose('127.0.0.1:8080');
$server->attach($kernel); // registered after the workers' hook, so it stops first

exit($kernel->run(static function (Kernel $kernel) use ($supervisor, $server): void {
    $supervisor->start();
    $server->start();
    echo 'listening on http://', $server->addresses()[0], " (master pid ", getmypid(), ")\n";

    $kernel->awaitStop();
}));
```

Start it and call the new route. The `worker` field shows that another process did the work:

```
$ php apps/hello/main.php 2>/dev/null
listening on http://127.0.0.1:8080 (master pid 427356)
```

```
$ curl http://127.0.0.1:8080/primes/5000000
{"limit":5000000,"primes":348513,"worker":427359}
$ curl -w ' %{http_code}\n' http://127.0.0.1:8080/primes/abc
{"error":"limit must be a number from 2 to 10000000"} 422
```

While a ten-million call was running (0.55 s), a request to `/hello/ana` was answered in under a millisecond: the master only waits for the answer, and its loop stays free.

What the new parts do:

- `#[RpcMethod('primes.count')]` names a method the master can call. Its parameters are filled by name from the call's array. A `Cancellation` parameter is given by the framework.
- `WorkerRuntime::run()` serves the calls until the master says goodbye.
- `Supervisor::register()` declares the worker; `start()` launches it. If it crashes, the supervisor starts it again.
- `$supervisor->call()` suspends the handler until the worker answers. Every failure is an `RpcException`.
- The shutdown hooks run last registered first: on Ctrl-C the server stops first, then the worker is ended in order.

With logs shown, Ctrl-C prints the server stopping, the worker draining (`"type":"draining"`), and the worker exiting. One of those lines is a `hello.WARNING: worker output` record holding the worker's `INFO` line "the worker ends: its master closed the connection". It is not an error: the master logs everything a worker writes to stderr at `warning` level ([Logging](logging.md#logs-from-workers)).

## Next steps

- [Masters and Workers](masters-and-workers.md): why the work is split this way.
- [Defining Workers](workers.md) and [Calling Workers](calling-workers.md): progress, cancellation, errors, pools.
- [Routing](routing.md), [Handlers](handlers.md) and [Middleware](middleware.md): more of the HTTP server.
- [Directory Structure](structure.md): splitting this file into `src/` classes and `worker.php`.
- [Deployment](deployment.md): turning `apps/hello` into a phar or a single executable.
