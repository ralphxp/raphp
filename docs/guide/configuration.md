# Configuration

Raphp has a project manifest, `raphp.json`, read by `ConfigLoader` into an immutable `Config` object, and a few environment variables. This page says what each key does today, and where your own settings can go.

> **Note:** nothing loads `raphp.json` for you, and none of the examples has one. You call `ConfigLoader` yourself. Of everything it reads, only the log level is used by the framework (through the [service container](container.md)). The other sections are checked and handed to you, but no part of Raphp acts on them yet: declare workers in code ([Defining Workers](workers.md)) and describe packaging in `build.json` ([Deployment](deployment.md)).

## Loading the manifest

```php
<?php

declare(strict_types=1);

use Raphp\Core\Config\ConfigLoader;
use Raphp\Core\Config\InvalidConfigException;

require __DIR__ . '/../../vendor/autoload.php';

try {
    $config = (new ConfigLoader())->load(__DIR__ . '/raphp.json', getenv());
} catch (InvalidConfigException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(2);
}

echo "name:      {$config->name}\n";
echo "entry:     {$config->entry}\n";
echo "base path: {$config->basePath}\n";
echo "log level: {$config->logLevel->value}\n";
foreach ($config->workers as $worker) {
    echo "worker:    {$worker->name} runs {$worker->entry}, pool {$worker->pool}\n";
}
```

Pass `getenv()` as the second argument. The loader reads no environment by itself, so a test can pass any array it likes.

With this `raphp.json` beside the script:

```json
{
    "name": "acme/reporter",
    "entry": "main.php",
    "workers": {
        "reports": { "entry": "worker.php", "pool": 2 }
    }
}
```

it prints:

```
name:      acme/reporter
entry:     main.php
base path: /home/you/raphp/apps/reporter
log level: info
worker:    reports runs worker.php, pool 2
```

`$config->basePath` is the real directory that holds the manifest.

## The keys of `raphp.json`

Only `name` and `entry` are required.

| Key | Value | In `Config` |
|---|---|---|
| `name` | `vendor/package`: lowercase letters, digits, `.`, `_`, `-` | `name` |
| `entry` | the entry script, a relative path inside the project | `entry` |
| `workers` | an object keyed by worker name; each has `entry` (required) and `pool` (1 to 256, default 1) | `workers`, an array of `WorkerConfig` |
| `ui` | `enabled` (boolean, default `false`) and `backend` (a name, default `"default"`) | `ui`, a `UiConfig` |
| `libs` | an object of native library name to version constraint (a string) | `libs` |
| `php` | `extensions` (a list of names such as `"sodium"`) and `ini` (setting name to string, number or boolean) | `php`, a `PhpConfig` |
| `build` | `output` (a relative path, required in this section) and `embedShim` (boolean, default `true`) | `build`, a `BuildConfig` or null |

The rules every value follows:

- Paths (`entry`, `workers.*.entry`, `build.output`) are relative, with no `/` at the start, no `.` or `..` segments, and no backslashes. The loader checks their shape, not that the file exists.
- Strings are at most 1,024 bytes and have no control characters. The file is at most 1 MiB, with no byte order mark.
- An explicit `null` is an error, not "absent". A key may not be all digits.

## Validation errors

Validation is strict: an unknown key is an error, so a typo cannot pass silently. Every problem is reported together in one `InvalidConfigException` (up to 50, then a count of the rest). With this file:

```json
{
    "name": "Reporter",
    "entry": "/srv/main.php",
    "colour": "blue",
    "workers": { "reports": { "pool": 0 } }
}
```

and `RAPHP_LOG_LEVEL=loud`, the script above prints and exits with 2:

```
Invalid configuration (/home/you/raphp/apps/reporter/raphp.json):
  - colour: unknown key; allowed here: name, entry, workers, ui, libs, php, build
  - name: must look like 'vendor/package' (lowercase letters, digits, '.', '_' and '-'), got 'Reporter'
  - entry: must be a clean relative path inside the project (no leading '/', no '.', '..' or empty segments, no backslashes or control characters), got '/srv/main.php'
  - workers.reports.entry: is required
  - workers.reports.pool: must be an integer from 1 to 256
  - RAPHP_LOG_LEVEL: 'loud' is not a log level; use one of: emergency, alert, critical, error, warning, notice, info, debug
```

`$error->problems()` gives the same lines as a list.

> **Note:** if a JSON object repeats a key, PHP keeps the last value and no error is reported.

## Environment variables

### Read by `ConfigLoader`

These count only when you pass `getenv()` to `load()`. An empty value counts as unset.

| Variable | Value | Effect |
|---|---|---|
| `RAPHP_LOG_LEVEL` | a PSR-3 level name, default `info` | sets `$config->logLevel` |
| `RAPHP_UI_ENABLED` | `1`, `true`, `yes`, `on` or `0`, `false`, `no`, `off` | replaces `ui.enabled` from the file |
| `RAPHP_IPC_TRACE` | the same booleans, default off | sets `$config->ipcTrace`; nothing reads it yet |

```
$ RAPHP_LOG_LEVEL=debug php apps/reporter/main.php | grep log
log level: debug
```

`LoggerFactory::create()` does not read `RAPHP_LOG_LEVEL` itself: you pass a level. Pass `$config->logLevel` to make the variable count, or use the [container](container.md), which does that.

### Read by the code directly

| Variable | Read by | Effect |
|---|---|---|
| `SSL_CERT_FILE` | `Tls::systemCaFile()` | the bundle of trusted authorities for HTTPS and TLS clients, when it names a readable file |
| `REVOLT_DRIVER` | Revolt | picks the event-loop driver class instead of the best one installed |

A worker inherits the master's environment, plus the `environment` array of its `WorkerDefinition`.

### Read by the build scripts

`RAPHP_EMBED_SHIM`, `RAPHP_PHP_BUILD_DIR`, `RAPHP_MICRO`, `RAPHP_SPC` and `RAPHP_PHP_CLI` are described in [Deployment](deployment.md).

## Your own settings

An application made from the template ([Your First Application](first-application.md)) keeps its settings in `config/`
and this machine's values in `.env`. Both are read once, at start, the same way in the master and in every worker.

**`config/*.php`** each return an array; the file name is the key (`config/app.php` is `app`), read by dotted keys
through `Raphp\Core\App\Settings`, which the container gives to anything that asks for it by type:

```php
// config/mail.php
return [
    'host' => $env('MAIL_HOST', 'localhost'),
    'port' => (int) $env('MAIL_PORT', 25),
    'tls' => $env('MAIL_TLS', true),
];
```

```php
$settings->get('mail.host');            // 'localhost', or MAIL_HOST
$settings->get('mail.timeout', 10.0);   // the default: no such key
```

Settings are immutable once loaded. A file name is lower case (letters, digits, `-` and `_`); a file that returns
anything but an array stops the start, with every such problem listed.

**`$env('KEY', default)`** is the only way to the environment the files are given: it reads the process's environment
first, then `.env`, then the default. The words `true`, `false` and `null`, in any case, become those values. There is
no global `env()` function.

**`.env`** is read strictly, as data, never as a script:

- one `KEY=value` a line; blank lines and lines starting with `#` are skipped;
- a key is a letter or `_`, then letters, digits and `_`; a key given twice is refused;
- an unquoted value is trimmed, and ` #` starts a comment; `'single quotes'` are taken as written; `"double quotes"`
  know `\n`, `\t`, `\"` and `\\`;
- `$` is an ordinary character: no interpolation, no command substitution; `export KEY=value` is refused.

A mistake stops the start with the file and the line, never the value (it may be a secret):

```
raphp: Invalid configuration (/path/to/app/.env):
  - line 2: APP_NAME is given twice
```

`.env` is not committed (the template's
`.gitignore`) and not packed by the build unless `build.json` says `"env": true`; give a packed program its values in
its environment.

**The framework reads a few settings** (the template's `config/app.php` sets them from `.env`):

| Setting | `.env` | What it does |
|---|---|---|
| `app.listen` | `APP_LISTEN` | the address `raphp serve` listens on |
| `app.debug` | `APP_DEBUG` | debug log lines, and an exception's details on the error page ([Error Handling](errors.md#error-pages)) |
| `app.views` | `APP_VIEWS` | the folder of the views, relative to the application or absolute; without the setting, `resources/views/` when it is there ([Views](views.md)) |
| `database.migrations` | `DB_MIGRATIONS` | the folder of the migrations, relative to the application or absolute; `database/migrations/` without it ([Migrations](migrations.md)) |
| `app.metrics_token` | `METRICS_TOKEN` | the token Prometheus sends to read `/metrics` from another machine; none: this machine only ([Health and Metrics](health-and-metrics.md)) |

A program that does not use the template can still read settings its own way: environment variables with `getenv()`,
command-line options (a worker gets the ones you list in `extraArguments` of its `WorkerDefinition`), or
`Settings::load($directory, getenv(), DotEnv::load($file))` itself. Whichever you pick, read it in one place and pass
plain values on, so that tests can pass their own.

## Seeing the settings: `raphp config`

`raphp config` prints every setting as the application reads it, `.env` and the environment applied, by dotted name;
`--json` gives one JSON object instead.

```
$ vendor/bin/raphp config
app.name      "Shop"
app.debug     false
app.listen    "127.0.0.1:8080"
app.key       "********"
database.url  "postgresql://app:********@db:5432/app"
```

Secrets are masked, never printed: a setting whose last part names one (`password`, `secret`, `token`, `key`,
`credential`, `private`, `salt`, `auth`, `dsn`, `cookie`), and the password in a URL or in a DSN (`password=`, `pwd=`)
of any other value. An empty secret shows as `""`: not set. The output is for reading, not for scripts that need the
values; those read `Settings` themselves.

## See also

- [`ConfigLoader`](../api/Core-Config.md#configloader) and [`Config`](../api/Core-Config.md#config) in the API reference.
- [`Settings`](../api/Core-App.md#settings) and [`DotEnv`](../api/Core-App.md#dotenv) in the API reference.
- [Logging](logging.md) for log levels and the log format.
