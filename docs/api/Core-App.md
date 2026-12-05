# `Raphp\Core\App`

Generated from the code; do not edit by hand ([index](README.md)).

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
