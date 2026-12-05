<?php

declare(strict_types=1);

namespace Raphp\Examples\HttpServer;

use JsonException;
use Psr\Log\LoggerInterface;
use Raphp\Error\RequestTimeoutException;
use Raphp\Error\RpcException;
use Raphp\Error\WorkerCrashedException;
use Raphp\Error\WorkerUnavailableException;
use Raphp\Http\HttpStatus;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Supervisor\Supervisor;

/**
 * The JSON API. The heavy work goes to the `primes` worker; the server only checks the input and answers.
 *
 *   GET  /api/health          {"ok": true, "stats": {...}}
 *   POST /api/primes          {"limit": 1000000}  ->  {"limit": ..., "primes": ..., "largest": ..., "milliseconds": ..., "pid": ...}
 *   POST /api/crash           (only with --allow-crash) a worker kills itself during the request  ->  503
 *
 * Errors are JSON too: 400 for a body that is not the JSON asked for, 422 for a limit out of range, 503 when the worker
 * crashed during the request or is not there (it comes back by itself), 504 when it took too long.
 */
final readonly class Api
{
    public const string WORKER = 'primes';

    public function __construct(
        private Supervisor $supervisor,
        private Feed $feed,
        private Stats $stats,
        private LoggerInterface $logger,
        private float $jobTimeout = 30.0,
    ) {}

    public function health(): Response
    {
        return self::json(HttpStatus::OK, ['ok' => true, 'stats' => $this->stats->snapshot(0)]);
    }

    public function primes(Request $request): Response
    {
        try {
            $body = json_decode($request->getBody()->buffer(), true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return self::json(HttpStatus::BAD_REQUEST, ['error' => 'the body must be JSON: {"limit": N}']);
        }
        $limit = is_array($body) ? ($body['limit'] ?? null) : null;
        if (!is_int($limit)) {
            return self::json(HttpStatus::BAD_REQUEST, ['error' => 'the body must be JSON: {"limit": N}']);
        }
        if ($limit < 2 || $limit > PrimesService::MAX_LIMIT) {
            return self::json(HttpStatus::UNPROCESSABLE_ENTITY, ['error' => 'limit must be 2 to ' . PrimesService::MAX_LIMIT]);
        }

        return $this->call('primes.count', ['limit' => $limit]);
    }

    public function crash(): Response
    {
        return $this->call('primes.crash', []);
    }

    /** @param array<string, mixed> $params */
    private function call(string $method, array $params): Response
    {
        try {
            /** @var array<string, mixed> $result */
            $result = $this->supervisor->call(self::WORKER, $method, $params, $this->jobTimeout);
        } catch (WorkerCrashedException|WorkerUnavailableException $error) {
            return $this->failed(HttpStatus::SERVICE_UNAVAILABLE, 'the worker stopped during the request; it is being restarted, try again', $method, $error);
        } catch (RequestTimeoutException $error) {
            return $this->failed(HttpStatus::GATEWAY_TIMEOUT, 'the work took too long', $method, $error);
        } catch (RpcException $error) {
            return $this->failed(HttpStatus::INTERNAL_SERVER_ERROR, 'the work failed', $method, $error);
        }
        ++$this->stats->jobs;
        $this->feed->job($result);

        return self::json(HttpStatus::OK, $result);
    }

    private function failed(int $status, string $message, string $method, RpcException $error): Response
    {
        ++$this->stats->failedJobs;
        $this->logger->warning("{$method} failed: {$error->getMessage()}", ['code' => $error->wireCode()]);
        $this->feed->job(['error' => $message, 'status' => $status]);

        return self::json($status, ['error' => $message, 'code' => $error->wireCode()]);
    }

    /** @param array<string, mixed> $data */
    private static function json(int $status, array $data): Response
    {
        return new Response($status, ['content-type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
    }
}
