<?php

declare(strict_types=1);

namespace Raphp\Core\App;

use Closure;
use InvalidArgumentException;
use Raphp\Core\App;
use Raphp\Core\App\Internal\Inspect;
use Raphp\Core\Config\InvalidConfigException;
use Raphp\Database\DatabaseException;
use Raphp\Database\MigrationException;
use Raphp\Worker\WorkerArguments;

/**
 * The `raphp` command (D99, D101): finds the application (`--app=PATH`, or the current folder), loads its
 * `bootstrap/app.php` and runs a command. The supervisor starts workers as this same command with `--role=worker`, so
 * master and workers load the application the same way.
 *
 *   raphp serve [--listen=HOST:PORT]   serve the application (the address: `app.listen` in the settings, or 127.0.0.1:8080)
 *   raphp new NAME [--web]             a new application from the project template (D101; --gui and --mobile: not yet)
 *   raphp routes [--json]              the routes the application serves (P11.8)
 *   raphp config [--json]              the settings, with their secrets masked (P11.8)
 *   raphp schedule [--json]            the scheduled tasks, and when each runs next (P11.9)
 *   raphp migrate                      apply the migrations of `database/migrations/` not yet applied (P11.8)
 *   raphp migrate:status [--json]      the migrations, applied and not
 *   raphp migrate:rollback [--steps=N] undo the last batch of migrations, or the last N
 *   raphp help                         the commands, the application's own included
 *   raphp NAME [arguments]             one of the application's own commands
 *
 * An application with no `vendor/` folder of its own (one inside Raphp's repository, as the template and the examples
 * are) has its `composer.json` `psr-4` autoload map registered by the launcher, so it runs from Raphp's checkout.
 */
final class Launcher
{
    /** Raphp's own commands; an application's cannot take these names. */
    public const array COMMANDS = ['serve', 'help', 'new', 'routes', 'config', 'schedule', 'migrate', 'migrate:status', 'migrate:rollback'];

    public const int EXIT_USAGE = 2;

    /**
     * @param resource $out
     * @param resource $err
     */
    public function __construct(
        private $out = STDOUT,
        private $err = STDERR,
    ) {}

    /**
     * @param list<string> $argv as PHP gives it: the script first, then the arguments
     *
     * @return int the exit code
     */
    public function run(array $argv, string $cwd): int
    {
        $directory = $cwd;
        $arguments = [];
        foreach (\array_slice($argv, 1) as $argument) {
            if (str_starts_with($argument, '--app=')) {
                $directory = self::absolute(substr($argument, 6), $cwd);

                continue;
            }
            $arguments[] = $argument;
        }

        if (WorkerArguments::isWorker($argv)) {
            try {
                $worker = WorkerArguments::parse($argv);
            } catch (InvalidArgumentException $e) {
                return $this->fail($e->getMessage(), self::EXIT_USAGE);
            }
            $app = $this->load($directory);

            return $app === null ? 1 : $app->work($worker);
        }

        $command = $arguments[0] ?? 'help';
        $rest = \array_slice($arguments, 1);
        if ($command === 'new') {
            return $this->newProject($rest, $cwd);
        }
        if ($command === 'help' || $command === '--help' || $command === '-h') {
            return $this->help(is_file("{$directory}/bootstrap/app.php") ? $this->load($directory) : null);
        }
        $app = $this->load($directory);
        if ($app === null) {
            return 1;
        }
        if ($command === 'serve') {
            return $this->serve($app, $rest);
        }
        if ($command === 'routes' || $command === 'config' || $command === 'schedule') {
            return $this->inspect($app, $command, $rest);
        }
        if ($command === 'migrate' || $command === 'migrate:status' || $command === 'migrate:rollback') {
            return $this->migrate($app, $command, $rest);
        }
        $own = $app->commands()[$command] ?? null;
        if ($own === null) {
            return $this->fail("raphp: no command {$command} (raphp help lists them)", self::EXIT_USAGE);
        }

        return ($own[1])($app, $rest);
    }

    /** @param list<string> $arguments */
    private function serve(App $app, array $arguments): int
    {
        $listen = $app->settings->get('app.listen', '127.0.0.1:8080');
        foreach ($arguments as $argument) {
            if (!str_starts_with($argument, '--listen=')) {
                return $this->fail('usage: raphp serve [--listen=HOST:PORT]', self::EXIT_USAGE);
            }
            $listen = substr($argument, 9);
        }
        if (!\is_string($listen) || $listen === '') {
            return $this->fail('raphp serve: the address (app.listen or --listen) is HOST:PORT', self::EXIT_USAGE);
        }

        try {
            return $app->serve($listen);
        } catch (AppException $e) {
            return $this->fail('raphp: ' . $e->getMessage(), 1);
        }
    }

    /** @param list<string> $arguments */
    private function inspect(App $app, string $command, array $arguments): int
    {
        if ($arguments !== [] && $arguments !== ['--json']) {
            return $this->fail("usage: raphp {$command} [--json]", self::EXIT_USAGE);
        }
        $json = $arguments === ['--json'];
        try {
            fwrite($this->out, match ($command) {
                'routes' => Inspect::routes($app->routeTable(), $json),
                'schedule' => Inspect::schedule($app->scheduleTable(), $json),
                default => Inspect::config(Inspect::settings($app), $json),
            });
        } catch (\Throwable $e) {
            return $this->fail("raphp {$command}: " . $e->getMessage(), 1);
        }

        return 0;
    }

    /** @param list<string> $arguments */
    private function migrate(App $app, string $command, array $arguments): int
    {
        $steps = null;
        $json = false;
        $usage = ['migrate' => '', 'migrate:status' => ' [--json]', 'migrate:rollback' => ' [--steps=N]'][$command];
        foreach ($arguments as $argument) {
            if ($command === 'migrate:status' && $argument === '--json' && !$json) {
                $json = true;
            } elseif ($command === 'migrate:rollback' && $steps === null && preg_match('/\A--steps=([1-9][0-9]{0,5})\z/', $argument, $match) === 1) {
                $steps = (int) $match[1];
            } else {
                return $this->fail("usage: raphp {$command}{$usage}", self::EXIT_USAGE);
            }
        }
        $out = $this->out;
        $told = static fn(string $done): Closure => static function (string $name, float $seconds) use ($out, $done): void {
            fwrite($out, \sprintf("%s %s (%.1f ms)\n", $done, $name, $seconds * 1000));
        };

        try {
            $migrations = $app->migrations();
            if ($command === 'migrate:status') {
                fwrite($this->out, Inspect::migrations($migrations->status(), $json));
            } elseif ($command === 'migrate') {
                if ($migrations->migrate($told('applied')) === []) {
                    fwrite($this->out, "nothing to migrate: every migration is applied\n");
                }
            } elseif ($migrations->rollback($steps, $told('rolled back')) === []) {
                fwrite($this->out, "nothing to roll back: no migration is applied\n");
            }
        } catch (AppException|InvalidConfigException|MigrationException|DatabaseException $e) {
            return $this->fail("raphp {$command}: " . $e->getMessage(), 1);
        }

        return 0;
    }

    /** @param list<string> $arguments */
    private function newProject(array $arguments, string $cwd): int
    {
        $kind = 'web';
        $name = null;
        foreach ($arguments as $argument) {
            if (str_starts_with($argument, '--') && \array_key_exists(substr($argument, 2), NewProject::KINDS)) {
                $kind = substr($argument, 2);
            } elseif ($name === null && !str_starts_with($argument, '-') && $argument !== '') {
                $name = $argument;
            } else {
                $name = null;

                break;
            }
        }
        if ($name === null) {
            return $this->fail('usage: raphp new NAME [--' . implode('|--', array_keys(NewProject::KINDS)) . ']', self::EXIT_USAGE);
        }
        try {
            fwrite($this->out, (new NewProject())->create($kind, self::absolute($name, $cwd)));
        } catch (AppException $e) {
            return $this->fail('raphp new: ' . $e->getMessage(), 1);
        }

        return 0;
    }

    private function help(?App $app): int
    {
        $lines = [
            'usage: raphp [--app=PATH] COMMAND [arguments]',
            '',
            '  serve [--listen=HOST:PORT]   serve the application',
            '  new NAME [--web]             a new application from the template (gui and mobile: not yet)',
            '  routes [--json]              the routes the application serves',
            '  config [--json]              the settings, secrets masked',
            '  schedule [--json]            the scheduled tasks, and when each runs next',
            '  migrate                      apply the migrations not yet applied',
            '  migrate:status [--json]      the migrations, applied and not',
            '  migrate:rollback [--steps=N] undo the last batch of migrations, or the last N',
            '  help                         this list',
        ];
        foreach ($app?->commands() ?? [] as $name => [$summary]) {
            $lines[] = '  ' . str_pad($name, 29) . $summary;
        }
        fwrite($this->out, implode("\n", $lines) . "\n");

        return 0;
    }

    /**
     * The application of a folder, as the commands load it (its autoload map registered when it has no `vendor/`), or
     * null after saying why there is none.
     */
    public function load(string $directory): ?App
    {
        $file = "{$directory}/bootstrap/app.php";
        if (!is_file($file)) {
            $this->fail("raphp: {$directory} has no bootstrap/app.php: run raphp in an application's folder, or give --app=PATH", 1);

            return null;
        }
        self::autoload($directory);
        try {
            $app = (static fn(string $__file): mixed => require $__file)($file);
        } catch (InvalidConfigException $e) {
            $this->fail('raphp: ' . $e->getMessage(), 1);

            return null;
        }
        if (!$app instanceof App) {
            $this->fail("raphp: {$file} returns " . get_debug_type($app) . ', not the application (App::configure(...)->create())', 1);

            return null;
        }

        return $app;
    }

    /** Registers the application's `psr-4` map when it has no `vendor/` of its own. */
    private static function autoload(string $directory): void
    {
        if (is_dir("{$directory}/vendor") || !is_file("{$directory}/composer.json")) {
            return;
        }
        $manifest = json_decode((string) file_get_contents("{$directory}/composer.json"), true);
        $map = \is_array($manifest) && \is_array($manifest['autoload'] ?? null) && \is_array($manifest['autoload']['psr-4'] ?? null) ? $manifest['autoload']['psr-4'] : [];
        foreach ($map as $prefix => $path) {
            if (!\is_string($prefix) || !\is_string($path)) {
                continue;
            }
            $root = rtrim("{$directory}/{$path}", '/') . '/';
            spl_autoload_register(static function (string $class) use ($prefix, $root): void {
                if (str_starts_with($class, $prefix)) {
                    $file = $root . str_replace('\\', '/', substr($class, \strlen($prefix))) . '.php';
                    if (is_file($file)) {
                        require $file;
                    }
                }
            });
        }
    }

    private static function absolute(string $path, string $cwd): string
    {
        $absolute = str_starts_with($path, '/') || preg_match('#\A([A-Za-z]:[\\\\/]|phar://)#', $path) === 1 ? $path : "{$cwd}/{$path}";
        $real = realpath($absolute);

        return rtrim($real === false ? $absolute : $real, '/\\');
    }

    private function fail(string $message, int $code): int
    {
        fwrite($this->err, $message . "\n");

        return $code;
    }
}
