<?php

declare(strict_types=1);

namespace Raphp\Core\App;

use Closure;
use InvalidArgumentException;
use Raphp\Core\App;
use Raphp\Core\Config\InvalidConfigException;
use Raphp\Database\Database;
use Raphp\Database\DatabaseConfig;
use Raphp\Schedule\Schedule;
use Raphp\Supervisor\Supervisor;

/**
 * Builds an {@see App}: `App::configure(basePath)`, then any of the `with…()` calls, then `create()`. Each call returns
 * a new builder.
 */
final readonly class AppBuilder
{
    /**
     * @param list<string> $routes
     * @param array<string, AppWorker> $workers
     * @param array<string, mixed> $services
     * @param array<string, array{string, Closure(App, list<string>): int}> $commands
     * @param (Closure(Schedule, mixed...): void)|null $schedule
     */
    public function __construct(
        private string $basePath,
        private array $routes = ['routes/web.php'],
        private string $config = 'config',
        private ?string $dotEnv = '.env',
        private array $workers = [],
        private array $services = [],
        private array $commands = [],
        private ?string $database = null,
        private ?string $health = null,
        private ?string $metrics = null,
        private ?Closure $schedule = null,
    ) {}

    /** The routes files, relative to the base path (`routes/web.php` unless given). */
    public function withRoutes(string ...$files): self
    {
        return $this->with(routes: array_values($files));
    }

    /**
     * The settings folder, relative to the base path (`config` unless given), and the `.env` file (`.env`; null for
     * none).
     */
    public function withConfig(string $directory = 'config', ?string $dotEnv = '.env'): self
    {
        return $this->with(config: $directory, dotEnv: $dotEnv);
    }

    /** @throws InvalidArgumentException when two workers have the same name */
    public function withWorkers(AppWorker ...$workers): self
    {
        $byName = $this->workers;
        foreach ($workers as $worker) {
            if (isset($byName[$worker->name])) {
                throw new InvalidArgumentException("two workers are named {$worker->name}");
            }
            $byName[$worker->name] = $worker;
        }

        return $this->with(workers: $byName);
    }

    /**
     * A PostgreSQL database (plan P11.2, D102), as `config/database.php` gives it (see {@see DatabaseConfig}): a pool of
     * database workers named `$name`, and {@see Database} in the container. The master never calls PDO itself.
     */
    public function withDatabase(string $name = 'db'): self
    {
        return $this->with(database: $name);
    }

    /**
     * Health checks (plan P11.7): `GET $path` answers 200 while the server runs, `GET $path/ready` 200 once every pool
     * of workers has a member ready and 503 until then (see {@see \Raphp\Http\Health}).
     */
    public function withHealth(string $path = '/health'): self
    {
        return $this->with(health: $path);
    }

    /**
     * Metrics for Prometheus (plan P11.7) at `GET $path`: requests by route and status, their durations, the workers'
     * states, the event loop's lag (see {@see \Raphp\Http\Metrics}). Read only from this machine, unless the setting
     * `app.metrics_token` (METRICS_TOKEN in the template) is given: then by anyone sending it as a bearer token.
     */
    public function withMetrics(string $path = '/metrics'): self
    {
        return $this->with(metrics: $path);
    }

    /**
     * Tasks run on a schedule, in the master (plan P11.9): `$define` is given the {@see Schedule} first, and the other
     * things it asks for by type from the container (the {@see Database}, your services). See
     * {@see \Raphp\Schedule\Scheduler} for how they run.
     *
     * ```php
     * ->withSchedule(static function (Schedule $schedule, Database $db): void {
     *     $schedule->call('sessions.prune', '0,30 * * * *', static fn() => $db->execute('DELETE FROM sessions WHERE expires < now()'));
     * })
     * ```
     *
     * @param Closure(Schedule, mixed...): void $define
     */
    public function withSchedule(Closure $define): self
    {
        return $this->with(schedule: $define);
    }

    /**
     * Definitions for the container (see {@see \Raphp\Core\Container\Container}), added to the ones given before.
     *
     * @param array<string, mixed> $definitions
     */
    public function withServices(array $definitions): self
    {
        return $this->with(services: [...$this->services, ...$definitions]);
    }

    /**
     * A command of the application's own, run as `raphp NAME [arguments]`.
     *
     * @param Closure(App, list<string>): int $run given the application and the arguments after the name; returns the exit code
     *
     * @throws InvalidArgumentException when the name is not usable or is one of Raphp's
     */
    public function withCommand(string $name, string $summary, Closure $run): self
    {
        if (preg_match('/\A[a-z][a-z0-9:-]*\z/', $name) !== 1 || \in_array($name, Launcher::COMMANDS, true)) {
            throw new InvalidArgumentException("{$name} cannot be a command's name: lower case, and not one of " . implode(', ', Launcher::COMMANDS));
        }

        return $this->with(commands: [...$this->commands, $name => [$summary, $run]]);
    }

    /**
     * Reads the settings and makes the application.
     *
     * @throws InvalidConfigException when `.env`, a settings file or, with {@see self::withDatabase()}, the database settings are not valid
     */
    public function create(): App
    {
        $base = rtrim($this->basePath, '/\\');
        $environment = getenv();
        $dotEnv = $this->dotEnv === null ? [] : DotEnv::load("{$base}/{$this->dotEnv}");
        $settings = Settings::load("{$base}/{$this->config}", $environment, $dotEnv);
        $workers = $this->workers;
        $services = $this->services;
        $name = $this->database;
        $database = null;
        if ($name !== null) {
            if (isset($workers[$name])) {
                throw new InvalidArgumentException("two workers are named {$name}: the database's and another");
            }
            $database = DatabaseConfig::fromSettings($settings);
            $workers[$name] = Database::worker($database, $name);
            $services[Database::class] ??= static fn(Supervisor $supervisor): Database => new Database($supervisor, $name, $database->timeout);
        }

        return new App($base, $settings, $this->routes, $workers, $services, $this->commands, $this->health, $this->metrics, $database, $this->schedule);
    }

    /**
     * @param list<string>|null $routes
     * @param array<string, AppWorker>|null $workers
     * @param array<string, mixed>|null $services
     * @param array<string, array{string, Closure(App, list<string>): int}>|null $commands
     * @param (Closure(Schedule, mixed...): void)|null $schedule
     */
    private function with(?array $routes = null, ?string $config = null, string|false|null $dotEnv = false, ?array $workers = null, ?array $services = null, ?array $commands = null, ?string $database = null, ?string $health = null, ?string $metrics = null, ?Closure $schedule = null): self
    {
        return new self(
            $this->basePath,
            $routes ?? $this->routes,
            $config ?? $this->config,
            $dotEnv === false ? $this->dotEnv : $dotEnv,
            $workers ?? $this->workers,
            $services ?? $this->services,
            $commands ?? $this->commands,
            $database ?? $this->database,
            $health ?? $this->health,
            $metrics ?? $this->metrics,
            $schedule ?? $this->schedule,
        );
    }
}
