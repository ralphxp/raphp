<?php

declare(strict_types=1);

namespace Raphp\Examples\HttpServer;

/** What the server has done, for `/api/health` and the feed. */
final class Stats
{
    public int $requests = 0;

    public int $jobs = 0;

    public int $failedJobs = 0;

    private readonly float $started;

    public function __construct()
    {
        $this->started = microtime(true);
    }

    /** @return array{uptime: float, requests: int, jobs: int, failed_jobs: int, feed_clients: int, memory: int} */
    public function snapshot(int $feedClients): array
    {
        return [
            'uptime' => round(microtime(true) - $this->started, 1),
            'requests' => $this->requests,
            'jobs' => $this->jobs,
            'failed_jobs' => $this->failedJobs,
            'feed_clients' => $feedClients,
            'memory' => memory_get_usage(),
        ];
    }
}
