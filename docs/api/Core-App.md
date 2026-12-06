# `Raphp\Core\App`

Generated from the code; do not edit by hand ([index](README.md)).

## AppBuilder

`final readonly class Raphp\Core\App\AppBuilder`

Builds an `App`: `App::configure(basePath)`, then any of the `with…()` calls, then `create()`. Each call returns
a new builder.

### AppBuilder::__construct()

```php
public function __construct(
    private string $basePath,
    private array $routes = ['routes/web.php'],
    private string $config = 'config',
    private ?string $dotEnv = '.env',
    private array $workers = [],
    private array $services = [],
    private array $commands = [],
    private ?string $database = NULL,
    private ?string $health = NULL,
    private ?string $metrics = NULL,
    private ?Closure $schedule = NULL,
)
```

- `@param` list<string> $routes
- `@param` array<string, AppWorker> $workers
- `@param` array<string, mixed> $services
- `@param` array<string, array{string, Closure(App, list<string>): int}> $commands
- `@param` (Closure(Schedule, mixed...): void)|null $schedule

### AppBuilder::withRoutes()

```php
public function withRoutes(string ...$files): Raphp\Core\App\AppBuilder
```

The routes files, relative to the base path (`routes/web.php` unless given).

### AppBuilder::withConfig()

```php
public function withConfig(string $directory = 'config', ?string $dotEnv = '.env'): Raphp\Core\App\AppBuilder
```

The settings folder, relative to the base path (`config` unless given), and the `.env` file (`.env`; null for
none).

### AppBuilder::withWorkers()

```php
public function withWorkers(Raphp\Core\App\AppWorker ...$workers): Raphp\Core\App\AppBuilder
```

- `@throws` InvalidArgumentException when two workers have the same name

### AppBuilder::withDatabase()

```php
public function withDatabase(string $name = 'db'): Raphp\Core\App\AppBuilder
```

A PostgreSQL database (plan P11.2, D102), as `config/database.php` gives it (see `DatabaseConfig`): a pool of
database workers named `$name`, and `Database` in the container. The master never calls PDO itself.

### AppBuilder::withHealth()

```php
public function withHealth(string $path = '/health'): Raphp\Core\App\AppBuilder
```

Health checks (plan P11.7): `GET $path` answers 200 while the server runs, `GET $path/ready` 200 once every pool
of workers has a member ready and 503 until then (see `\Raphp\Http\Health`).

### AppBuilder::withMetrics()

```php
public function withMetrics(string $path = '/metrics'): Raphp\Core\App\AppBuilder
```

Metrics for Prometheus (plan P11.7) at `GET $path`: requests by route and status, their durations, the workers'
states, the event loop's lag (see `\Raphp\Http\Metrics`). Read only from this machine, unless the setting
`app.metrics_token` (METRICS_TOKEN in the template) is given: then by anyone sending it as a bearer token.

### AppBuilder::withSchedule()

```php
public function withSchedule(Closure $define): Raphp\Core\App\AppBuilder
```

Tasks run on a schedule, in the master (plan P11.9): `$define` is given the `Schedule` first, and the other
things it asks for by type from the container (the `Database`, your services). See
`\Raphp\Schedule\Scheduler` for how they run.

```php
->withSchedule(static function (Schedule $schedule, Database $db): void {
    $schedule->call('sessions.prune', '0,30 * * * *', static fn() => $db->execute('DELETE FROM sessions WHERE expires < now()'));
})
```

- `@param` Closure(Schedule, mixed...): void $define

### AppBuilder::withServices()

```php
public function withServices(array $definitions): Raphp\Core\App\AppBuilder
```

Definitions for the container (see `\Raphp\Core\Container\Container`), added to the ones given before.

- `@param` array<string, mixed> $definitions

### AppBuilder::withCommand()

```php
public function withCommand(string $name, string $summary, Closure $run): Raphp\Core\App\AppBuilder
```

A command of the application's own, run as `raphp NAME [arguments]`.

- `@param` Closure(App, list<string>): int $run given the application and the arguments after the name; returns the exit code
- `@throws` InvalidArgumentException when the name is not usable or is one of Raphp's

### AppBuilder::create()

```php
public function create(): Raphp\Core\App
```

Reads the settings and makes the application.

- `@throws` InvalidConfigException when `.env`, a settings file or, with `self::withDatabase()`, the database settings are not valid

## AppException

`final class Raphp\Core\App\AppException` extends `RuntimeException`

An application's files are not what the launcher expects (a routes file that is missing or returns no closure).

## AppWorker

`final readonly class Raphp\Core\App\AppWorker`

A pool of workers an application declares with `AppBuilder::withWorkers()`: the master starts `$pool` copies of
the program in the worker role, and each one registers its handlers with `$handlers`, whose first parameter is the
`\Raphp\Rpc\HandlerRegistry` (the others come from the container).

```php
new AppWorker('passwords', static function (HandlerRegistry $handlers): void {
    (new SodiumPasswordHasher())->register($handlers);
}, pool: 2)
```

### AppWorker::__construct()

```php
public function __construct(
    public string $name,
    public Closure $handlers,
    public int $pool = 1,
    public Raphp\Supervisor\RestartPolicy $restart = new \Raphp\Supervisor\RestartPolicy(),
)
```

- `@param` Closure(\Raphp\Rpc\HandlerRegistry, mixed...): void $handlers
- `@throws` \InvalidArgumentException when the name or the pool is not valid

## DotEnv

`final class Raphp\Core\App\DotEnv`

A strict reader of `.env` files (D99): one `KEY=value` a line, nothing that runs or expands.

- Blank lines and lines starting with `#` are skipped.
- A key is a letter or `_`, then letters, digits and `_`; a key given twice is refused.
- A value is unquoted (trimmed; ` #` starts a comment), in single quotes (taken as written), or in double quotes
  (`\n`, `\t`, `\"` and `\\` are escapes; nothing else is). Nothing may follow a closing quote but a comment.
- `$` is an ordinary character everywhere: there is no interpolation and no command substitution.
- `export KEY=value` is refused rather than half understood: the file is not a shell script.

Problems name the file and the line, never a value: a value may be a secret.

### DotEnv::parse()

```php
public static function parse(string $contents, string $source = '.env'): array
```

- `@return` array<string, string>
- `@throws` InvalidConfigException when a line is not understood or a key is given twice

### DotEnv::load()

```php
public static function load(string $path): array
```

Reads a `.env` file; an absent file is no values.

- `@return` array<string, string>
- `@throws` InvalidConfigException when the file cannot be read or is not valid

## Launcher

`final class Raphp\Core\App\Launcher`

The `raphp` command (D99, D101): finds the application (`--app=PATH`, or the current folder), loads its
`bootstrap/app.php` and runs a command. The supervisor starts workers as this same command with `--role=worker`, so
master and workers load the application the same way.

  raphp serve [--listen=HOST:PORT]   serve the application (the address: `app.listen` in the settings, or 127.0.0.1:8080)
  raphp new NAME [--web]             a new application from the project template (D101; --gui and --mobile: not yet)
  raphp routes [--json]              the routes the application serves (P11.8)
  raphp config [--json]              the settings, with their secrets masked (P11.8)
  raphp schedule [--json]            the scheduled tasks, and when each runs next (P11.9)
  raphp migrate                      apply the migrations of `database/migrations/` not yet applied (P11.8)
  raphp migrate:status [--json]      the migrations, applied and not
  raphp migrate:rollback [--steps=N] undo the last batch of migrations, or the last N
  raphp help                         the commands, the application's own included
  raphp NAME [arguments]             one of the application's own commands

An application with no `vendor/` folder of its own (one inside Raphp's repository, as the template and the examples
are) has its `composer.json` `psr-4` autoload map registered by the launcher, so it runs from Raphp's checkout.

Constants:

- `COMMANDS = array`: Raphp's own commands; an application's cannot take these names.
- `EXIT_USAGE = 2`

### Launcher::__construct()

```php
public function __construct(private $out = Raphp\Core\App\STDOUT, private $err = Raphp\Core\App\STDERR)
```

- `@param` resource $out
- `@param` resource $err

### Launcher::run()

```php
public function run(array $argv, string $cwd): int
```

- `@param` list<string> $argv as PHP gives it: the script first, then the arguments
- `@return` int the exit code

### Launcher::load()

```php
public function load(string $directory): ?Raphp\Core\App
```

The application of a folder, as the commands load it (its autoload map registered when it has no `vendor/`), or
null after saying why there is none.

## NewProject

`final readonly class Raphp\Core\App\NewProject`

`raphp new NAME [--web]` (D101): a new application from one of Raphp's project templates, the folders of `project/`
(`raphp/project`). The kinds: `web` now; `gui` and `mobile` are planned and say so.

Constants:

- `KINDS = array`: The kinds of project, and why one has no template yet.

### NewProject::__construct()

```php
public function __construct(?string $templates = NULL)
```

- `@param` string|null $templates the folder of the templates; null for this framework's own `project/`

### NewProject::create()

```php
public function create(string $kind, string $target): string
```

Makes the application; returns what to tell the developer, or throws with why it could not.

- `@throws` AppException when the kind has no template, or the folder exists and is not empty

## Settings

`final readonly class Raphp\Core\App\Settings`

An application's settings (D99): what the files of its `config/` folder return, read by dotted keys
(`$settings->get('app.name')` is the `name` entry of `config/app.php`). Immutable once loaded, and loaded the same
way in the master and in every worker.

Each `config/*.php` returns an array. Inside it, `$env('KEY', default)` reads the environment: the process's own
first, then the application's `.env`. That closure is the only way to the environment the files are given; it
exists while they load and nowhere else. `$env` turns the words `true`, `false` and `null` (in any case) into
those values, so `$env('APP_DEBUG', false)` is a boolean.

Not to be confused with `\Raphp\Core\Config\Config`, the `raphp.json` manifest for building and running.

### Settings::__construct()

```php
public function __construct(private array $values = [])
```

- `@param` array<string, mixed> $values

### Settings::load()

```php
public static function load(string $directory, array $environment = [], array $dotEnv = []): Raphp\Core\App\Settings
```

Loads every `*.php` of the folder, in name order; the file name without `.php` is its key. An absent folder is
no settings.

- `@param` array<string, string> $environment the process's environment (usually `getenv()`); it wins over `.env`
- `@param` array<string, string> $dotEnv the application's `.env`, read by `DotEnv`
- `@throws` InvalidConfigException when a file does not return an array or its name is not usable as a key

### Settings::get()

```php
public function get(string $key, mixed $default = NULL): mixed
```

The setting at a dotted key (`app.name`), or the default when there is none.

### Settings::has()

```php
public function has(string $key): bool
```

### Settings::all()

```php
public function all(): array
```

- `@return` array<string, mixed> every setting, by file
