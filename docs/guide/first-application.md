# Your First Application

This page makes a small web application in three steps: a new application from Raphp's project template, a route that answers JSON, then a slow computation moved into a worker process. Every step runs as shown.

Raphp comes as two parts (D101):

- **the framework**, `raphp/framework`: the library and the `raphp` command;
- **the project**, `raphp/project`: the template a new application starts from. Today there is one kind, `web`. A `gui` kind (desktop windows) and a `mobile` kind (cross-platform) are planned: `raphp new --gui` and `--mobile` say they are not available yet.

You need a working copy of the repository first ([Installation](installation.md)). Every command below runs from its root.

## Step 1: a new application

```sh
bin/raphp new apps/hello
```

```
made /path/to/raphp/apps/hello (web)

  cd /path/to/raphp/apps/hello
  composer install
  vendor/bin/raphp serve
```

That is what you will run once Raphp is on Packagist: the application then installs the framework into its own `vendor/`. Inside the repository you can skip `composer install`: the repository's `bin/raphp` runs the application, and registers its `App\` classes itself because it has no `vendor/` of its own.

```sh
bin/raphp serve --app=apps/hello
```

```
listening on http://127.0.0.1:8080
```

Open `http://127.0.0.1:8080/`, or call it from a second terminal:

```
$ curl http://127.0.0.1:8080/hello/ana
Hello, ana!
```

Press Ctrl-C to stop it (exit code 130). `--listen=127.0.0.1:9000` serves on another address; so does `APP_LISTEN` in `apps/hello/.env`.

The application is these files, and nothing in them requires Composer's autoloader:

```
apps/hello/
├── bootstrap/app.php     the application: what `raphp` loads, in the server and in every worker
├── routes/web.php        the routes
├── config/app.php        the settings, read as $settings->get('app.name')
├── config/database.php   the database, once bootstrap/app.php calls ->withDatabase() (Databases)
├── app/                  your classes, namespace App\ (app/Http/Controllers/HomeController.php)
├── resources/views/      the pages: home.php in layouts/app.php (Views)
├── resources/errors/     the pages for a 404 and a 500 (Error Handling)
├── .env                  this machine's values (made from .env.example; not committed, not packed)
├── .env.example
├── composer.json         requires raphp/framework
└── build.json            how to pack it (Deployment)
```

`bootstrap/app.php` **returns** the application rather than running it:

```php
return App::configure(dirname(__DIR__))
    ->withRoutes('routes/web.php')
    ->withHealth()     // GET /health and /health/ready
    ->withMetrics()    // GET /metrics, for Prometheus
    ->create();
```

`raphp help --app=apps/hello` lists the commands. [Directory Structure](structure.md) says what each file is for; [Health and Metrics](health-and-metrics.md) what the two `with` lines give.

## Step 2: a route that answers JSON

Replace `apps/hello/routes/web.php` with:

```php
<?php

declare(strict_types=1);

use App\Http\Controllers\HomeController;
use Raphp\Http\HttpStatus;
use Raphp\Http\Router;
use Raphp\Http\Routes;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;

return static function (Routes $routes): void {
    $routes->get('/', [HomeController::class, 'index'], name: 'home');
    $routes->group(prefix: '/api', name: 'api.', routes: static function (Routes $api): void {
        $api->get('/hello/{name}', static function (Request $request): Response {
            $name = Router::parameters($request)['name'];

            return new Response(HttpStatus::OK, ['content-type' => 'application/json'], json_encode(['message' => "hello, {$name}"], JSON_THROW_ON_ERROR));
        }, name: 'hello');
    });
};
```

```
$ curl -i http://127.0.0.1:8080/api/hello/ana
HTTP/1.1 200 OK
content-type: application/json
...

{"message":"hello, ana"}
$ curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8080/nowhere
404
```

- The routes file returns a closure. Its first parameter is the `Routes` registrar; ask for anything else the container holds by its type (`Settings $settings`, `LoggerInterface $logger`, your own services), and it is given.
- `group()` adds a path prefix, a name prefix and, if you give them, middleware to the routes inside it.
- `[HomeController::class, 'index']` is a controller: the container makes it once, when the route is declared, with what its constructor asks for (here the settings and the views: it answers with `$views->response('home', ['name' => ...])`, the page in `resources/views/home.php`; see [Views](views.md)). It is shared by every request, so it keeps no request's state.
- `{name}` is a route parameter. [Routing](routing.md) and [Responses](responses.md) cover the rest.

## Step 3: move slow work into a worker

Counting the primes below ten million takes about half a second of CPU. Done inside a handler, it would freeze the whole server for that time: one process, one event loop. So it goes to a **worker**, a separate PHP process that the master starts and supervises.

Save the slow work as `apps/hello/app/PrimeService.php`:

```php
<?php

declare(strict_types=1);

namespace App;

use Raphp\Async\Cancellation;
use Raphp\Rpc\Attribute\RpcMethod;

use function Raphp\Async\delay;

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

        return ['limit' => $limit, 'primes' => substr_count($sieve, "\1"), 'worker' => getmypid()];
    }
}
```

Declare a pool of workers for it in `apps/hello/bootstrap/app.php`:

```php
<?php

declare(strict_types=1);

use App\PrimeService;
use Psr\Container\ContainerInterface;
use Raphp\Core\App;
use Raphp\Core\App\AppWorker;
use Raphp\Rpc\AttributeHandlers;
use Raphp\Rpc\HandlerRegistry;
use Raphp\Rpc\MethodCatalog;

return App::configure(dirname(__DIR__))
    ->withRoutes('routes/web.php')
    ->withHealth()
    ->withMetrics()
    ->withWorkers(new AppWorker('primes', static function (HandlerRegistry $handlers, ContainerInterface $container): void {
        (new AttributeHandlers($container))->register($handlers, MethodCatalog::fromClasses([PrimeService::class]));
    }, pool: 2))
    ->create();
```

And call it from a route: add this inside the `/api` group of `routes/web.php`, with `use Raphp\Supervisor\Supervisor;` and `use Raphp\Error\RpcException;` at the top:

```php
        $api->get('/primes/{limit}', static function (Request $request) use ($supervisor): Response {
            $limit = filter_var(Router::parameters($request)['limit'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 2, 'max_range' => 10_000_000]]);
            if ($limit === false) {
                return new Response(HttpStatus::UNPROCESSABLE_ENTITY, ['content-type' => 'application/json'], '{"error":"limit must be a number from 2 to 10000000"}');
            }
            try {
                return new Response(HttpStatus::OK, ['content-type' => 'application/json'], json_encode($supervisor->call('primes', 'primes.count', ['limit' => $limit], timeout: 30.0), JSON_THROW_ON_ERROR));
            } catch (RpcException $error) {
                return new Response(HttpStatus::SERVICE_UNAVAILABLE, ['content-type' => 'application/json'], json_encode(['error' => $error->getMessage()], JSON_THROW_ON_ERROR));
            }
        });
```

The routes closure now needs the supervisor, so ask for it, and hand it to the group:

```php
return static function (Routes $routes, Supervisor $supervisor): void {
    // ...
    $routes->group(prefix: '/api', name: 'api.', routes: static function (Routes $api) use ($supervisor): void {
```

Start it again and call the new route. The `worker` field shows that another process did the work:

```
$ curl http://127.0.0.1:8080/api/primes/5000000
{"limit":5000000,"primes":348513,"worker":427359}
$ curl -w ' %{http_code}\n' http://127.0.0.1:8080/api/primes/abc
{"error":"limit must be a number from 2 to 10000000"} 422
```

While a ten-million call runs, `/api/hello/ana` is answered at once: the master only waits for the answer, and its loop stays free.

What the new parts do:

- `AppWorker('primes', ..., pool: 2)` declares two worker processes. `raphp serve` starts them as **itself** again, with `--role=worker`: the worker loads the same `bootstrap/app.php` and runs the closure, whose first parameter is the `HandlerRegistry` to fill (the others come from the container).
- `#[RpcMethod('primes.count')]` names a method the master can call; its parameters are filled by name from the call's array. A `Cancellation` parameter is given by the framework.
- `$supervisor->call()` suspends the handler until a worker answers. Every failure is an `RpcException`. If a worker crashes, the supervisor starts it again.
- On Ctrl-C the server stops first, then the workers are ended in order.

## Settings and `.env`

`config/app.php` returns an array; each file of `config/` is a key, so `$settings->get('app.name')` is its `name`:

```php
return [
    'name' => $env('APP_NAME', 'Raphp'),
    'debug' => $env('APP_DEBUG', false),
    'listen' => $env('APP_LISTEN', '127.0.0.1:8080'),
];
```

`$env('KEY', default)` reads the process's environment first, then `.env`; the words `true`, `false` and `null` become those values. `.env` is one `KEY=value` a line, with quotes and `#` comments, and nothing that runs or expands. [Configuration](configuration.md#your-own-settings) has the rules.

## Without the template

The template is a convention, not a requirement. A single PHP file that requires the autoloader, makes a `Kernel`, an `HttpServer` and a `Supervisor` and runs them still works; `examples/http-server/main.php` is built that way. [Masters and Workers](masters-and-workers.md) and [Application Lifecycle](lifecycle.md) explain the parts the `raphp` command puts together for you.

## Next steps

- [Masters and Workers](masters-and-workers.md): why the work is split this way.
- [Defining Workers](workers.md) and [Calling Workers](calling-workers.md): progress, cancellation, errors, pools.
- [Routing](routing.md), [Handlers](handlers.md) and [Middleware](middleware.md): more of the HTTP server.
- [Databases](databases.md): PostgreSQL through database workers.
- [Directory Structure](structure.md): what each file of the application is for.
- [Deployment](deployment.md): turning `apps/hello` into a phar or a single executable.
