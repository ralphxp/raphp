# Directory Structure

Where the framework, the project template, the examples, the docs and the build scripts live in the repository, and how an application is laid out.

Raphp is two parts (D101): **the framework** (`raphp/framework`, this repository: the library and the `raphp` command) and **the project** (`raphp/project`, the template in `project/web/` that `raphp new` copies). Until Raphp is on Packagist, applications live inside the repository, in a folder such as `apps/<name>/`, and the repository's `bin/raphp` runs them; the build script packs a folder of the repository.

## The repository

```
raphp/
├── bin/raphp             the raphp command: serve, new, help (vendor/bin/raphp in an application)
├── php/
│   ├── src/              the framework: namespace Raphp\ (PSR-4)
│   └── tests/            the PHPUnit tests: namespace Raphp\Tests\
├── project/
│   └── web/              the project template (raphp/project) that raphp new copies; gui and mobile: planned
├── examples/             complete applications to read and copy
│   ├── headless-worker/  a master and a worker, no window
│   ├── http-server/      JSON API, static files, WebSocket feed, workers
│   ├── web-app/          sign-up, login, forms, sessions, signed links, traces (in the template's layout)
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

## An application

`raphp new apps/shop` makes this (the `web` template, `project/web`):

```
apps/shop/
├── bootstrap/app.php     the application: returns App::configure(...)->create()
├── routes/web.php        the routes: returns a closure over the Routes registrar
├── config/               the settings: each file returns an array (config/app.php is the "app" key)
├── app/                  your classes, namespace App\ (PSR-4, in composer.json)
│   └── Http/Controllers/
├── resources/views/      the views: home.php, layouts/app.php (Views)
├── resources/errors/     the error pages: 404.php, 500.php (Error Handling)
├── .env                  this machine's values; not committed (.gitignore), not packed
├── .env.example          the keys .env holds, committed
├── composer.json         requires raphp/framework
├── build.json            how to pack it (Deployment)
└── README.md
```

None of these files requires Composer's autoloader, and there is no entry script: `vendor/bin/raphp` (or the repository's `bin/raphp --app=apps/shop`) finds the application, loads `bootstrap/app.php`, and runs a command.

### The application: `bootstrap/app.php`

It **returns** the application rather than running it, so the same file serves the server and every worker:

```php
return App::configure(dirname(__DIR__))
    ->withRoutes('routes/web.php')                       // the default; several files are allowed
    ->withConfig('config', dotEnv: '.env')               // the defaults
    ->withWorkers(new AppWorker('mail', static function (HandlerRegistry $handlers): void {
        $handlers->register('mail.send', static fn(RpcRequest $request): bool => /* ... */ true);
    }, pool: 2))
    ->withServices([ServerLimits::class => new ServerLimits(bodyBytes: 64 * 1024)])   // container definitions
    ->withCommand('import', 'import the catalogue', static fn(App $app, array $arguments): int => 0)
    ->create();
```

- **Workers**: `raphp serve` starts each pool as the same program again with `--role=worker`; the worker loads this file and runs the pool's closure. Its first parameter is the `HandlerRegistry` to fill; the others come from the container by type. [Defining Workers](workers.md).
- **Services**: definitions for the container ([the container](container.md)), available by type to routes files, controllers, worker setups and commands. It also holds the `Settings`, the logger, the `HttpServer`, the `Supervisor` and the `Kernel`. A `ServerLimits` among them sets the server's limits.
- **Commands**: `raphp import` runs the closure with the application and the arguments after the name; `raphp help` lists them. A command that serves calls `$app->serve($listen, $started)` (`examples/web-app/src/SelfCheck.php` does).

### The routes: `routes/web.php`

```php
return static function (Routes $routes): void {
    $routes->get('/', [HomeController::class, 'index'], name: 'home');
    $routes->group(prefix: '/admin', middleware: [RequireLogin::class], name: 'admin.', routes: static function (Routes $admin): void {
        $admin->get('/users/{id}', [UserController::class, 'show'], name: 'users.show');
    });
};
```

`get`, `post`, `put`, `patch`, `delete` and `match([...])` add routes. A group adds a path prefix, middleware (instances, or classes the container makes) and a name prefix; groups nest. A controller is `[Class::class, 'method']`: the container makes it once, when the route is declared, so a mistake shows at start. Raphp keeps no global state: there is no static `Route::` facade, only the registrar the file is given. [Routing](routing.md).

### The views: `resources/views/`

The pages, written as HTML with PHP in them: `home.php` is the home page, and it is drawn inside `layouts/app.php`. `HomeController` asks the container for `Views` and calls `$views->response('home', [...])`. The views are compiled once, at start. The folder is the setting `app.views` (`APP_VIEWS`). [Views](views.md).

### The error pages: `resources/errors/`

`404.php` and `500.php` are the pages a browser gets for a path with no route and for an exception; add `403.php` or any other status the same way. A JSON client gets JSON instead. [Error Handling](errors.md#error-pages).

### The settings: `config/` and `.env`

Each `config/*.php` returns an array and is read by dotted keys: `$settings->get('app.name')`. `$env('KEY', default)` inside them reads the environment, then `.env`. [Configuration](configuration.md#your-own-settings).

### Classes: `app/`

`composer.json` maps `App\` to `app/`. Inside the repository, where the application has no `vendor/` of its own, `bin/raphp` registers that mapping itself, so nothing needs to be added to the repository's `composer.json`.

## A plain entry script

The template is a convention, not a requirement. The older examples (`examples/http-server`, `headless-worker`, `hello-gui`, `docs-site`) are one entry script that serves both roles:

```
examples/http-server/
├── main.php       the entry script: master and worker in one program
├── worker.php     the worker's setup, required by main.php
├── src/           the application's classes (PSR-4)
├── public/        static files the server sends
├── build.json     how to pack it (Deployment)
└── README.md
```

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

The `raphp` command does exactly this for an application made from the template. [Masters and Workers](masters-and-workers.md) explains the two roles.

### Classes of a plain script: `src/`

A plain script's namespace is mapped in the repository's `composer.json`, under `autoload-dev`, `psr-4`:

```json
"Acme\\Shop\\": "apps/shop/src/"
```

then `composer dump-autoload`. When you pack it, the build reads the mapping from `build.json` instead.

### Static files: `public/`

Files the HTTP server sends as they are: HTML, CSS, JavaScript. `examples/http-server` loads them all into memory at start (`StaticFiles::load(__DIR__ . '/public')`), so no file is read while a request is waiting. Resolve paths from `__DIR__`: the folder keeps its place relative to the entry script inside a package.

### Packing: `build.json`

```json
{
    "name": "http-server",
    "entry": "main.php",
    "autoload": {
        "Raphp\\Examples\\HttpServer\\": "src/"
    }
}
```

An application made from the template names no `entry`: the `raphp` launcher is its entry.

The keys are described in [Deployment](deployment.md#describing-the-application-buildjson).

### Optional: `raphp.json`

The project manifest of [Configuration](configuration.md). None of the examples has one, because nothing in the framework needs it yet.

## Small programs

A single `main.php` is fine for a small program or a tool: the service class, the worker branch and the master in one file. For a web application, start from the template ([Your First Application](first-application.md)).
