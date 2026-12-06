<?php

/**
 * The application: what `vendor/bin/raphp` loads, in the server and in every worker. It returns the application
 * rather than running it.
 */

declare(strict_types=1);

use Raphp\Core\App;

return App::configure(dirname(__DIR__))
    ->withRoutes('routes/web.php')
    // GET /health and /health/ready for a load balancer; GET /metrics for Prometheus (this machine only, or METRICS_TOKEN)
    ->withHealth()
    ->withMetrics()
    // PostgreSQL, through a pool of database workers (config/database.php, DATABASE_URL in .env):
    // ->withDatabase()
    // Tasks at set times, run by the server (cron expressions; raphp schedule lists them):
    // ->withSchedule(static function (Raphp\Schedule\Schedule $schedule): void {
    //     $schedule->call('cleanup', '0 3 * * *', static fn() => ...);
    // })
    // Work that would hold up the server (hashing, images, reports) goes to a pool of workers:
    // ->withWorkers(new Raphp\Core\App\AppWorker('reports', static function (Raphp\Rpc\HandlerRegistry $handlers): void {
    //     $handlers->register('report.build', static fn(Raphp\Rpc\RpcRequest $request): array => [...]);
    // }, pool: 2))
    ->create();
