<?php

declare(strict_types=1);

namespace Raphp\Core;

use Closure;
use Phar;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Raphp\Core\App\AppBuilder;
use Raphp\Core\App\AppException;
use Raphp\Core\App\AppWorker;
use Raphp\Core\App\Settings;
use Raphp\Core\Clock\SystemClock;
use Raphp\Core\Config\InvalidConfigException;
use Raphp\Core\Container\Container;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Database\DatabaseConfig;
use Raphp\Database\Migrations;
use Raphp\Http\ErrorPages;
use Raphp\Http\Health;
use Raphp\Http\HttpServer;
use Raphp\Http\Metrics;
use Raphp\Http\Routes;
use Raphp\Http\ServerLimits;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Rpc\HandlerRegistry;
use Raphp\Schedule\Schedule;
use Raphp\Schedule\Scheduler;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;
use Raphp\View\Views;
use Raphp\Worker\WorkerArguments;
use Raphp\Worker\WorkerRuntime;
use ReflectionFunction;

/**
 * An application in the skeleton's shape (D99): what `bootstrap/app.php` returns, and what the `raphp` command runs.
 *
 * ```php
 * // bootstrap/app.php
 * return App::configure(dirname(__DIR__))
 *     ->withRoutes('routes/web.php')
 *     ->withWorkers(new AppWorker('passwords', static fn(HandlerRegistry $handlers) => (new SodiumPasswordHasher())->register($handlers), pool: 2))
 *     ->create();
 * ```
 *
 * Built, it has read its settings (`config/*.php`, with `.env`) and nothing more: the server, the workers and the
 * container are made by {@see self::serve()} in the master and by {@see self::work()} in a worker, so loading the file
 * costs little and the same file serves both roles. Routes files and worker handlers are closures whose first
 * parameter is given (the {@see Routes}, the {@see HandlerRegistry}); their other parameters come from the container,
 * by type, which holds the settings, the logger, the server, the supervisor and the application's own services.
 * A {@see ServerLimits} among the services (`withServices([ServerLimits::class => new ServerLimits(...)])`) sets the
 * server's limits.
 */
final class App
{
    /**
     * @param list<string> $routes routes files, relative to the base path
     * @param array<string, AppWorker> $workers by name
     * @param array<string, mixed> $services container definitions
     * @param array<string, array{string, Closure(self, list<string>): int}> $commands by name: summary, run
     * @param DatabaseConfig|null $database the database of {@see AppBuilder::withDatabase()}; null: none
     * @param (Closure(Schedule, mixed...): void)|null $schedule the schedule of {@see AppBuilder::withSchedule()}
     */
    public function __construct(
        public readonly string $basePath,
        public readonly Settings $settings,
        private readonly array $routes = [],
        private readonly array $workers = [],
        private readonly array $services = [],
        private readonly array $commands = [],
        private readonly ?string $healthPath = null,
        private readonly ?string $metricsPath = null,
        public readonly ?DatabaseConfig $database = null,
        private readonly ?Closure $schedule = null,
    ) {}

    public static function configure(string $basePath): AppBuilder
    {
        return new AppBuilder($basePath);
    }

    /** @return array<string, array{string, Closure(self, list<string>): int}> the application's own commands */
    public function commands(): array
    {
        return $this->commands;
    }

    /**
     * Runs the master: starts the workers, serves the routes on `$listen` until stopped (Ctrl-C, SIGTERM, or
     * `$started` stopping the kernel), and returns the exit code. Workers are started as this same program again (the
     * single executable, the phar, or PHP with the script that is running: the `raphp` launcher).
     *
     * @param Closure(string, Kernel, ContainerInterface): void|null $started called once the server listens, with its
     *                                                                      address; without it, the master prints the
     *                                                                      address and waits for a stop
     */
    public function serve(string $listen, ?Closure $started = null, ?LoggerInterface $logger = null): int
    {
        $logger ??= (new LoggerFactory())->create($this->settings->get('app.debug') === true ? LogLevel::Debug : LogLevel::Info, channel: 'master');
        [$server, $supervisor, $kernel, $container, $metrics, $scheduler] = $this->assemble($logger);
        if ($metrics !== null) {
            $metrics->start();
            $kernel->onShutdown(static fn() => $metrics->stop(), 'metrics');
        }
        $server->expose($listen);
        $kernel->onShutdown(static fn() => $supervisor->stop(), 'workers');
        $server->attach($kernel);

        if ($scheduler !== null) {
            $kernel->onShutdown(static fn() => $scheduler->stop(), 'schedule');
        }

        return $kernel->run(static function (Kernel $kernel) use ($supervisor, $server, $container, $started, $scheduler): void {
            $supervisor->start();
            $server->start();
            $scheduler?->start();
            $address = $server->addresses()[0];
            if ($started === null) {
                fwrite(STDOUT, "listening on http://{$address}\n");
                $kernel->awaitStop();

                return;
            }
            $started($address, $kernel, $container);
        });
    }

    /**
     * The routes the application serves, as `raphp routes` lists them (plan P11.8): its routes files are run as for
     * {@see self::serve()}, with nothing started.
     *
     * @return list<array{method: string, pattern: string, name: ?string}>
     */
    public function routeTable(): array
    {
        return $this->assemble(new NullLogger())[0]->routes();
    }

    /**
     * The scheduled tasks, as `raphp schedule` lists them (plan P11.9), with the next time each runs.
     *
     * @return list<array{name: string, cron: string, timezone: string, next: string}>
     *
     * @throws AppException when the application has no schedule
     */
    public function scheduleTable(): array
    {
        $scheduler = $this->assemble(new NullLogger())[5];
        if ($scheduler === null) {
            throw new AppException('the application has no schedule: call ->withSchedule(...) in bootstrap/app.php');
        }
        $next = $scheduler->upcoming();
        $rows = [];
        foreach ($scheduler->schedule->tasks() as $task) {
            $rows[] = ['name' => $task->name, 'cron' => $task->cron->expression, 'timezone' => $task->cron->timezone->getName(), 'next' => $next[$task->name]->format('Y-m-d H:i P')];
        }

        return $rows;
    }

    /**
     * The migrations of the application's database (plan P11.8), from the folder the setting `database.migrations`
     * names (DB_MIGRATIONS in the template), relative to the application or absolute; `database/migrations/` without
     * the setting.
     *
     * @throws AppException when the application has no database
     * @throws InvalidConfigException when `database.migrations` is not a path
     */
    public function migrations(): Migrations
    {
        if ($this->database === null) {
            throw new AppException('the application has no database: call ->withDatabase() in bootstrap/app.php');
        }
        $setting = $this->settings->get('database.migrations', 'database/migrations');
        if (!\is_string($setting) || $setting === '') {
            throw InvalidConfigException::because('database.migrations', ['the folder of the migrations is a path, relative to the application or absolute (DB_MIGRATIONS)']);
        }

        return Migrations::of($this->database, $this->path($setting));
    }

    /**
     * The server with its routes, the supervisor with the workers declared (not started), the kernel, the container
     * the metrics and the scheduler: what {@see self::serve()} runs.
     *
     * @return array{HttpServer, Supervisor, Kernel, Container, ?Metrics, ?Scheduler}
     */
    private function assemble(LoggerInterface $logger): array
    {
        $supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), $logger), $logger);
        $self = $this->workers === [] ? [] : self::selfCommand();
        foreach ($this->workers as $worker) {
            $supervisor->register(new WorkerDefinition($worker->name, $self, pool: $worker->pool, restart: $worker->restart, extraArguments: ['--app=' . $this->basePath, '--pool=' . $worker->name]));
        }
        $limits = $this->services[ServerLimits::class] ?? null;
        $server = new HttpServer($logger, $limits instanceof ServerLimits ? $limits : new ServerLimits());
        // errors as pages (P11.4): resources/errors/{status}.php when there, HTML or JSON, details only with app.debug
        $server->useErrorPages(new ErrorPages($this->basePath . '/resources/errors', $this->settings->get('app.debug') === true, $logger));
        $kernel = new Kernel($logger);
        // health and metrics (P11.7), when turned on: the metrics first, so that they see every answer
        $states = $supervisor->states(...);
        $metrics = $this->metricsPath === null ? null : new Metrics($states);
        $health = $this->healthPath === null ? null : new Health($states);
        if ($metrics !== null) {
            $server->addMiddleware($metrics);
        }
        $made = [HttpServer::class => $server, Supervisor::class => $supervisor, Kernel::class => $kernel];
        $made += $metrics === null ? [] : [Metrics::class => $metrics];
        $made += $health === null ? [] : [Health::class => $health];
        // the views are compiled now: one that does not compile stops the start (P11.5)
        $container = $this->container($logger, [...$made, ...$this->views()]);
        foreach ($this->routes as $file) {
            self::callWithFirst(self::required($this->basePath . '/' . $file), new Routes($server, $container), $container);
        }
        if ($metrics !== null) {
            $token = $this->settings->get('app.metrics_token');
            $server->route('GET', $this->metricsPath, $metrics->endpoint(\is_string($token) ? $token : null));
        }
        if ($health !== null) {
            $server->route('GET', $this->healthPath, $health->live(...));
            $server->route('GET', rtrim($this->healthPath, '/') . '/ready', $health->ready(...));
        }

        // the schedule (P11.9), declared like the routes: the Schedule first, the rest from the container
        $scheduler = null;
        if ($this->schedule !== null) {
            $schedule = new Schedule();
            self::callWithFirst($this->schedule, $schedule, $container);
            $clock = $container->has(ClockInterface::class) ? $container->get(ClockInterface::class) : null;
            $scheduler = new Scheduler($schedule, $logger, $clock instanceof ClockInterface ? $clock : new SystemClock());
        }

        return [$server, $supervisor, $kernel, $container, $metrics, $scheduler];
    }

    /** Runs one worker of this application, as the supervisor started it; returns the exit code. */
    public function work(WorkerArguments $arguments, ?LoggerInterface $logger = null): int
    {
        $logger ??= (new LoggerFactory())->create(LogLevel::Warning, channel: $arguments->name);
        $pool = $arguments->options['pool'] ?? '';
        $worker = $this->workers[$pool] ?? null;
        if ($worker === null) {
            $logger->error("this application has no workers named {$pool}");

            return Kernel::EXIT_ERROR;
        }
        $handlers = new HandlerRegistry();
        self::callWithFirst($worker->handlers, $handlers, $this->container($logger));

        return (new WorkerRuntime($logger))->run($arguments, $handlers);
    }

    /**
     * The command that starts this program again: the single executable, the phar, or PHP and the running script.
     *
     * @return list<string>
     */
    private static function selfCommand(): array
    {
        $phar = Phar::running(false);
        $script = $_SERVER['SCRIPT_FILENAME'] ?? null;
        $script = \is_string($script) ? realpath($script) : false;

        return (new SelfCommand())->resolve($phar !== '' ? $phar : ($script === false ? null : $script));
    }

    /**
     * The views (P11.5), from the folder the setting `app.views` names (APP_VIEWS in the template), relative to the
     * application or absolute. Without the setting, `resources/views/` is used when it is there; a folder that is
     * named and missing stops the start.
     *
     * @return array<string, Views>
     *
     * @throws InvalidConfigException when `app.views` is not a path
     */
    private function views(): array
    {
        $setting = $this->settings->get('app.views');
        if ($setting === null) {
            $directory = $this->basePath . '/resources/views';

            return is_dir($directory) ? [Views::class => Views::load($directory)] : [];
        }
        if (!\is_string($setting) || $setting === '') {
            throw InvalidConfigException::because('app.views', ['the folder of the views is a path, relative to the application or absolute (APP_VIEWS)']);
        }

        return [Views::class => Views::load($this->path($setting))];
    }

    /** A path of the settings: relative to the application, or absolute. */
    private function path(string $setting): string
    {
        $absolute = str_starts_with($setting, '/') || preg_match('#\A([A-Za-z]:[\\\\/]|\\\\|phar://)#', $setting) === 1;

        return $absolute ? $setting : $this->basePath . '/' . $setting;
    }

    /** @param array<string, mixed> $made */
    private function container(LoggerInterface $logger, array $made = []): Container
    {
        return new Container([
            ...$this->services,
            Settings::class => $this->settings,
            LoggerInterface::class => $logger,
            self::class => $this,
            ...$made,
        ]);
    }

    /**
     * @return Closure(Routes, mixed...): mixed
     *
     * @throws AppException when the file is not there or returns no closure
     */
    private static function required(string $file): Closure
    {
        if (!is_file($file)) {
            throw new AppException("{$file} is not there");
        }
        $returned = (static fn(string $__file): mixed => require $__file)($file);
        if (!$returned instanceof Closure) {
            throw new AppException("{$file} returns " . get_debug_type($returned) . ', not a closure taking the Routes');
        }

        return $returned;
    }

    /**
     * Calls `$function` with `$first` as its first parameter, the others from the container.
     *
     * @template T of object
     *
     * @param Closure(T, mixed...): mixed $function
     * @param T $first
     */
    private static function callWithFirst(Closure $function, object $first, Container $container): void
    {
        $parameters = (new ReflectionFunction($function))->getParameters();
        $container->call($function, $parameters === [] ? [] : [$parameters[0]->getName() => $first]);
    }
}
