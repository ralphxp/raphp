<?php

declare(strict_types=1);

namespace Raphp\Core\App;

use Closure;
use Raphp\Core\Config\InvalidConfigException;

/**
 * An application's settings (D99): what the files of its `config/` folder return, read by dotted keys
 * (`$settings->get('app.name')` is the `name` entry of `config/app.php`). Immutable once loaded, and loaded the same
 * way in the master and in every worker.
 *
 * Each `config/*.php` returns an array. Inside it, `$env('KEY', default)` reads the environment: the process's own
 * first, then the application's `.env`. That closure is the only way to the environment the files are given; it
 * exists while they load and nowhere else. `$env` turns the words `true`, `false` and `null` (in any case) into
 * those values, so `$env('APP_DEBUG', false)` is a boolean.
 *
 * Not to be confused with {@see \Raphp\Core\Config\Config}, the `raphp.json` manifest for building and running.
 */
final readonly class Settings
{
    /** @param array<string, mixed> $values */
    public function __construct(private array $values = []) {}

    /**
     * Loads every `*.php` of the folder, in name order; the file name without `.php` is its key. An absent folder is
     * no settings.
     *
     * @param array<string, string> $environment the process's environment (usually `getenv()`); it wins over `.env`
     * @param array<string, string> $dotEnv the application's `.env`, read by {@see DotEnv}
     *
     * @throws InvalidConfigException when a file does not return an array or its name is not usable as a key
     */
    public static function load(string $directory, array $environment = [], array $dotEnv = []): self
    {
        if (!is_dir($directory)) {
            return new self();
        }
        $env = self::reader($environment, $dotEnv);
        $files = glob(rtrim($directory, '/\\') . '/*.php');
        $files = $files === false ? [] : $files;
        sort($files);
        $values = [];
        $problems = [];
        foreach ($files as $file) {
            $key = basename($file, '.php');
            if (preg_match('/\A[a-z][a-z0-9_-]*\z/', $key) !== 1) {
                $problems[] = basename($file) . ': a settings file is named in lower case (letters, digits, - and _)';

                continue;
            }
            $returned = self::include($file, $env);
            if (!\is_array($returned)) {
                $problems[] = basename($file) . ' returns ' . get_debug_type($returned) . ', not an array';

                continue;
            }
            $values[$key] = $returned;
        }
        if ($problems !== []) {
            throw InvalidConfigException::because($directory, $problems);
        }

        return new self($values);
    }

    /** The setting at a dotted key (`app.name`), or the default when there is none. */
    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->values;
        foreach (explode('.', $key) as $part) {
            if (!\is_array($value) || !\array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }

        return $value;
    }

    public function has(string $key): bool
    {
        $missing = new \stdClass();

        return $this->get($key, $missing) !== $missing;
    }

    /** @return array<string, mixed> every setting, by file */
    public function all(): array
    {
        return $this->values;
    }

    /**
     * @param array<string, string> $environment
     * @param array<string, string> $dotEnv
     *
     * @return Closure(string, mixed=): mixed
     */
    private static function reader(array $environment, array $dotEnv): Closure
    {
        return static function (string $key, mixed $default = null) use ($environment, $dotEnv): mixed {
            $value = $environment[$key] ?? $dotEnv[$key] ?? null;
            if ($value === null) {
                return $default;
            }

            return match (strtolower($value)) {
                'true' => true,
                'false' => false,
                'null' => null,
                default => $value,
            };
        };
    }

    /**
     * Includes a settings file with `$env` and nothing else of this class in its scope.
     *
     * @param Closure(string, mixed=): mixed $env
     */
    private static function include(string $file, Closure $env): mixed
    {
        return (static function (string $__file, Closure $env): mixed {
            return require $__file;
        })($file, $env);
    }
}
