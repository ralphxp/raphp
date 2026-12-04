# Service Container

`ContainerFactory` builds a PSR-11 container (Raphp's own `Raphp\Core\Container\Container`; PHP-DI's until P10.8) that knows Raphp's core services and builds your own classes from their constructor types. Using it is optional: the examples build their objects by hand.

## Creating the container

`create()` takes a `Config` ([Configuration](configuration.md)) and returns a `Psr\Container\ContainerInterface`.

```php
<?php

declare(strict_types=1);

use Raphp\Core\Config\Config;
use Raphp\Core\Config\ConfigLoader;
use Raphp\Core\Container\ContainerFactory;

require __DIR__ . '/../../vendor/autoload.php';

$config = (new ConfigLoader())->load(__DIR__ . '/raphp.json', getenv());
// or, with no manifest:
$config = new Config(name: 'acme/reporter', entry: 'main.php', basePath: __DIR__);

$container = (new ContainerFactory())->create($config);
```

It already knows these services:

| Id | What you get |
|---|---|
| `Raphp\Core\Config\Config` | the config you passed |
| `Psr\Log\LoggerInterface` | a `LoggerFactory` logger at `$config->logLevel`, channel `raphp`, writing to stderr, its times from the container's clock |
| `Psr\Clock\ClockInterface` | `SystemClock`: wall-clock time in UTC |
| `Raphp\Filesystem\Filesystem` | `CooperativeFilesystem` |

Each is built once, the first time it is asked for, and shared after that. Nothing else is registered: not the kernel, the supervisor or the HTTP server. Build those yourself, or add definitions for them.

## Autowiring your classes

A class whose constructor asks for known services, or for other autowirable classes, needs no definition. A parameter with a default keeps its default; one without is filled from its type, or given `null` when the type allows it.

```php
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Raphp\Filesystem\Filesystem;

final readonly class Reporter
{
    public function __construct(
        private LoggerInterface $logger,
        private ClockInterface $clock,
        private Filesystem $files,
    ) {}

    public function report(string $file): void
    {
        $lines = substr_count($this->files->read($file), "\n");
        $this->logger->info(basename($file) . ": {$lines} lines at {$this->clock->now()->format('H:i')}");
    }
}

$container->get(Reporter::class)->report(__FILE__);
```

```
[2026-12-02T17:51:09.222+00:00] raphp.INFO: main.php: 54 lines at 17:51
```

There are no attributes (`#[Inject]`): wire by constructor types, or with definitions. A class's constructor is read once per process.

## Overriding a service

The second argument of `create()` holds definitions, keyed by id. They replace the defaults with the same id. A test, for example, fixes the time:

```php
use Psr\Clock\ClockInterface;

use function Raphp\Core\Container\create;

final class FixedClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-01-01 09:30:00', new DateTimeZone('UTC'));
    }
}

$container = (new ContainerFactory())->create($config, [
    ClockInterface::class => create(FixedClock::class),
]);
$container->get(Reporter::class)->report(__FILE__);
```

```
[2026-01-01T09:30:00.000+00:00] raphp.INFO: main.php: 54 lines at 09:30
```

The log's own timestamp moved too: the default logger takes its time from the container's clock.

A definition is one of these functions of `Raphp\Core\Container` (PHP-DI's names, so code that used PHP-DI changes its imports), a closure, or a plain value:

| Definition | Builds |
|---|---|
| `autowire(Foo::class)` | `Foo` through its constructor, parameters from their types; `->constructorParameter('name', $value)` gives one by name |
| `create(Foo::class)` | `Foo` with only the parameters given by name, defaults and nulls |
| `factory(fn(Config $config) => ...)` or a bare closure | what the function returns; its parameters are filled like a constructor's, `ContainerInterface` is the container |
| `get('id')` | another entry |
| `value($closure)` | the closure itself, not what it returns |
| anything else | itself |

Use them to bind your own interfaces and settings:

```php
use function Raphp\Core\Container\autowire;
use function Raphp\Core\Container\get;

interface Greeter
{
    public function greet(): string;
}

final class PoliteGreeter implements Greeter
{
    public function __construct(private string $name) {}

    public function greet(): string
    {
        return "good day, {$this->name}";
    }
}

$container = (new ContainerFactory())->create($config, [
    Greeter::class => autowire(PoliteGreeter::class)->constructorParameter('name', get('greeting.name')),
    'greeting.name' => 'Ana',
]);
echo $container->get(Greeter::class)->greet(), "\n";   // good day, Ana
```

## Using a container in a worker

A worker builds its services in its own process, so it needs its own container. `AttributeHandlers` takes the services whose `#[RpcMethod]` methods the master calls from any PSR-11 container. With `ContainerFactory`, give the worker the logger it already made:

```php
use Psr\Log\LoggerInterface;
use Raphp\Core\Config\Config;
use Raphp\Core\Container\ContainerFactory;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Rpc\AttributeHandlers;
use Raphp\Rpc\MethodCatalog;
use Raphp\Worker\WorkerArguments;
use Raphp\Worker\WorkerRuntime;

if (WorkerArguments::isWorker($argv)) {
    $arguments = WorkerArguments::parse($argv);
    $logger = (new LoggerFactory())->create(LogLevel::Info, channel: $arguments->name);
    $config = new Config(name: 'acme/clock', entry: basename(__FILE__), basePath: __DIR__);
    $container = (new ContainerFactory())->create($config, [LoggerInterface::class => $logger]);
    $handlers = (new AttributeHandlers($container))->build(MethodCatalog::fromClasses([TimeService::class]));

    exit((new WorkerRuntime($logger))->run($arguments, $handlers));
}
```

`TimeService` asks for `ClockInterface` and `LoggerInterface` in its constructor and gets them. The services are taken from the container once, when the worker starts. A constructor parameter the container cannot fill is reported then, as an exception, before any call arrives.

The examples' workers use a bare container instead (`new Container([LoggerInterface::class => $logger])`). Both work.

## Constructors that wait

A constructor or factory may wait (a `delay()`, a network or worker call). Another fiber that asks for the same service meanwhile waits for it and gets the same one; if the build fails, both get its exception, and the next `get()` tries again. A circular dependency is reported with its chain (`circular dependency: a -> b -> a`), and a missing one with what needed it.

## See also

- [`ContainerFactory`](../api/Core-Container.md#containerfactory) in the API reference.
- [Testing](testing.md): replacing services in tests.
