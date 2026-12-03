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

There is no place for application settings in `raphp.json`: unknown keys are refused. Raphp has no `.env` loader and no settings class either. Until there is, use one of these:

- **Environment variables**, read in your entry script with `getenv()` and passed to your classes' constructors. A worker inherits them.
- **Command-line options**, as the examples do (`--listen=`, `--workers=`). A worker gets the options you list in `extraArguments` of its `WorkerDefinition`, in `WorkerArguments::$options`.
- **Your own JSON or PHP file**, read once at start, before the event loop runs (reading a small file then does no harm).

Whichever you pick, read it in one place and pass plain values on, so that tests can pass their own.

## See also

- [`ConfigLoader`](../api/Core-Config.md#configloader) and [`Config`](../api/Core-Config.md#config) in the API reference.
- [Logging](logging.md) for log levels and the log format.
