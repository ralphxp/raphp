# `Raphp\Core\Config`

Generated from the code; do not edit by hand ([index](README.md)).

## BuildConfig

`final readonly class Raphp\Core\Config\BuildConfig`

Options for building a standalone binary (FRAMEWORK 10).

### BuildConfig::__construct()

```php
public function __construct(public string $output, public bool $embedShim = true)
```

## Config

`final readonly class Raphp\Core\Config\Config`

The typed, immutable configuration of a Raphp application.

It is built from `raphp.json` plus environment overrides by `ConfigLoader`.
`logLevel` and `ipcTrace` come from the environment only (FRAMEWORK 9.2, 14).
`basePath` is the absolute, resolved directory that contains the manifest.

### Config::__construct()

```php
public function __construct(
    public string $name,
    public string $entry,
    public string $basePath,
    public array $workers = [],
    public Raphp\Core\Config\UiConfig $ui = new \Raphp\Core\Config\UiConfig(),
    public array $libs = [],
    public Raphp\Core\Config\PhpConfig $php = new \Raphp\Core\Config\PhpConfig(),
    public ?Raphp\Core\Config\BuildConfig $build = NULL,
    public Raphp\Core\Logging\LogLevel $logLevel = \Raphp\Core\Logging\LogLevel::Info,
    public bool $ipcTrace = false,
)
```

- `@param` array<string, WorkerConfig> $workers keyed by worker name
- `@param` array<string, string> $libs native library name to version constraint

## ConfigLoader

`final class Raphp\Core\Config\ConfigLoader`

Reads `raphp.json` and applies environment overrides, producing an immutable `Config`.

Validation is strict: unknown keys are errors, an explicit `null` is never treated as
"absent", names must be real names (never digits only, so PHP never turns a key into an
integer), and strings may not hold control characters. Every problem found is reported
together in one `InvalidConfigException`, capped at `Problems::MAX`. The loader reads no
global state: the caller passes the environment, usually `getenv()`, from the entry point.
A value that is not a string is reported as a problem, never a crash.

The file is resolved once with realpath() and that path is used for every check and for
reading, so the checks and the read see the same real local file. Stream wrappers such as
`file://` or `phar://` are not accepted.

Environment overrides (FRAMEWORK 9.2):
 - RAPHP_LOG_LEVEL   a PSR-3 level name, default "info"
 - RAPHP_IPC_TRACE   boolean, default false
 - RAPHP_UI_ENABLED  boolean, overrides `ui.enabled` from the file
An empty value counts as unset.

Known limitation: if a JSON object repeats a key, PHP keeps the last one without a warning.
Detecting that would need a custom JSON parser.

Constants:

- `MAX_BYTES = 1048576`: The largest manifest accepted, in bytes. A guard against accidents (FRAMEWORK 9.2).
- `MAX_POOL = 256`: The largest worker pool accepted. A guard against typos such as an extra zero (FRAMEWORK 9.2).
- `MAX_STRING_BYTES = 1024`: The longest single string accepted, in bytes (FRAMEWORK 9.2).

### ConfigLoader::load()

```php
public function load(string $file, array $environment = []): Raphp\Core\Config\Config
```

- `@param` array<string, mixed> $environment variables such as RAPHP_LOG_LEVEL, normally from getenv()
- `@throws` InvalidConfigException

## InvalidConfigException

`final class Raphp\Core\Config\InvalidConfigException` extends `Raphp\Error\RaphpException`

Thrown when a configuration file or environment value is not valid.

It carries the problems found (at most `Problems::MAX`) and says how many more were
left out. It is a `RaphpException`, but not an IPC error: it never crosses the wire.

### InvalidConfigException::because()

```php
public static function because(string $source, array $problems, int $omitted = 0): Raphp\Core\Config\InvalidConfigException
```

- `@param` list<string> $problems
- `@param` int $omitted how many further problems were found but are not listed

### InvalidConfigException::problems()

```php
public function problems(): array
```

- `@return` list<string>

## PhpConfig

`final readonly class Raphp\Core\Config\PhpConfig`

The PHP requirements of an application: extensions and ini settings.

### PhpConfig::__construct()

```php
public function __construct(public array $extensions = [], public array $ini = [])
```

- `@param` list<string> $extensions
- `@param` array<string, string> $ini

## UiConfig

`final readonly class Raphp\Core\Config\UiConfig`

The optional GUI section of the manifest. Headless is the default.

### UiConfig::__construct()

```php
public function __construct(public bool $enabled = false, public string $backend = 'default')
```

## WorkerConfig

`final readonly class Raphp\Core\Config\WorkerConfig`

One named worker from the manifest (FRAMEWORK 5.2, 9.2).

### WorkerConfig::__construct()

```php
public function __construct(public string $name, public string $entry, public int $pool = 1)
```
