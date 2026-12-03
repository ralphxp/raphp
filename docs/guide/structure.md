# Directory Structure

Where the framework, the examples, the docs and the build scripts live in the repository, and how to lay out an application folder.

> **Note:** applications currently live inside the repository. Raphp is not a Composer package you install into your own project ([Installation](installation.md)), and the build script only packs a folder of the repository. Put your application in a folder such as `apps/<name>/`, next to `examples/`.

## The repository

```
raphp/
├── php/
│   ├── src/              the framework: namespace Raphp\ (PSR-4)
│   └── tests/            the PHPUnit tests: namespace Raphp\Tests\
├── examples/             complete applications to read and copy
│   ├── headless-worker/  a master and a worker, no window
│   ├── http-server/      JSON API, static files, WebSocket feed, workers
│   ├── web-app/          sign-up, login, forms, sessions, signed links, traces
│   ├── hello-gui/        a window that scans a folder in a worker
│   └── docs-site/        these docs as a website
├── docs/
│   ├── guide/            this guide
│   ├── api/              the API reference, generated from the code (make api)
│   ├── build/            details of each packaging step
│   ├── protocol/         wire formats: IPC, HTTP, the shim's commands
│   ├── BLOCKING_CALLS.md which PHP calls stop the event loop
│   └── FRAMEWORK.md      the design and its reasons
├── shim/                 the native window library, in Rust
│   ├── raphp/src/        its source
│   ├── include/raphp.h   the C header PHP loads through FFI
│   └── target/           build output (make shim): release/libraphp.so
├── build/
│   ├── raphp-build.sh    packs an application: phar, single executable or bundle
│   ├── php/build.sh      builds the PHP used inside a single executable
│   ├── container-test.sh runs a packed executable in clean containers
│   ├── box/, binary/     pinned checksums and settings for the build
│   └── cache/            Box and staging folders (not in git)
├── tools/                benchmarks, API reference generator, test helpers
├── vendor/               Composer packages (composer install)
├── dist/                 default output of the build (not in git)
├── composer.json
└── Makefile              make help lists every command
```

The namespaces in `php/src` match the topics of this guide: `Core` (kernel, config, container, logging, clock), `Http`, `WebSocket`, `Supervisor`, `Worker`, `Rpc`, `Process`, `Filesystem`, `Network`, `Stream`, `Crypto`, `Async`, `Ui`, `Error`. Folders named `Internal` are not part of the public API; do not use their classes.

## An application folder

The examples share one layout. `examples/http-server` is the fullest:

```
examples/http-server/
├── main.php       the entry script: master and worker in one program
├── worker.php     the worker's setup, required by main.php
├── src/           the application's classes (PSR-4)
├── public/        static files the server sends
├── build.json     how to pack it (Deployment)
└── README.md
```

Copy this shape for your own application, for example `apps/shop/`.

### The entry script: `main.php`

One entry script serves both roles. The supervisor starts a worker by running the same program again with `--role=worker`, so the script checks that before anything else. From `examples/http-server/main.php`:

```php
require __DIR__ . '/../../vendor/autoload.php';

// One program, two roles: the supervisor starts workers as this same program with `--role=worker`.
if (WorkerArguments::isWorker($argv ?? [])) {
    require __DIR__ . '/worker.php'; // exits

    exit(1);
}

// ... the master: logger, supervisor, server, kernel
```

One entry is what makes packing work: a phar or a single executable has only one way in. So the master registers
**its own entry script** as the worker's command, never `worker.php`:

```php
$phar = Phar::running(false); // non-empty when this runs packed
$supervisor->register(new WorkerDefinition('api', (new SelfCommand())->resolve($phar !== '' ? $phar : __FILE__)));
```

`main.php` then `require`s `worker.php` when `WorkerArguments::isWorker($argv)` is true, as above. Registering
`worker.php` as a command of its own works when you run from the repository, but not once the application is packed.
[Masters and Workers](masters-and-workers.md) explains the two roles.

### The worker: `worker.php`

It parses the worker's command line, builds the services, and runs `WorkerRuntime`. From `examples/http-server/worker.php`:

```php
$logger = (new LoggerFactory())->create(LogLevel::Info, channel: $arguments->name);
$container = (new ContainerBuilder())
    ->useAttributes(false)
    ->addDefinitions([LoggerInterface::class => $logger])
    ->build();
$handlers = (new AttributeHandlers($container))->build(MethodCatalog::fromClasses([PrimesService::class]));

exit((new WorkerRuntime($logger))->run($arguments, $handlers));
```

The services whose methods the master calls (`PrimesService` here) live in `src/`. See [Defining Workers](workers.md).

### Classes: `src/`

Give your application a namespace and map it to its `src/` folder in the repository's `composer.json`. Open that
file, find `autoload-dev`, and add one line to its `psr-4` object, next to the examples' lines:

```json
"autoload-dev": {
    "psr-4": {
        "Raphp\\Tests\\": "php/tests/",
        "Raphp\\Examples\\HttpServer\\": "examples/http-server/src/",
        "Acme\\Shop\\": "apps/shop/src/"
    }
}
```

(The other examples' lines are left out here; keep them.)

The key is the namespace with a trailing `\\` (backslashes doubled, as JSON needs); the value is the folder,
relative to the repository root. Then regenerate Composer's autoloader:

```sh
composer dump-autoload
```

`Acme\Shop\Cart` now loads from `apps/shop/src/Cart.php`. Edit the file by hand: `composer config` cannot add
autoload entries (it answers "Setting autoload-dev.psr-4... does not exist or is not supported by this command").

That mapping is for running from the repository. When you pack the application, the build reads the mapping from
`build.json` instead and makes it a real autoload in the package.

### Static files: `public/`

Files the HTTP server sends as they are: HTML, CSS, JavaScript. `examples/http-server` loads them all into memory at start (`StaticFiles::load(__DIR__ . '/public')`), so no file is read while a request is waiting. Resolve paths from `__DIR__`: the folder keeps its place relative to the entry script inside a package.

### Packing: `build.json`

```json
{
    "name": "http-server",
    "entry": "main.php",
    "autoload": {
        "Raphp\\Examples\\HttpServer\\": "src/"
    },
    "exclude": [
        "league/commonmark"
    ]
}
```

The keys are described in [Deployment](deployment.md#describing-the-application-buildjson).

### Optional: `raphp.json`

The project manifest of [Configuration](configuration.md). None of the examples has one, because nothing in the framework needs it yet.

## Small applications

A single `main.php` is fine to start with: the service class, the worker branch and the master in one file, as in [Your First Application](first-application.md). Split it into `worker.php` and `src/` when it grows.
