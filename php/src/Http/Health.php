<?php

declare(strict_types=1);

namespace Raphp\Http;

use Closure;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Supervisor\WorkerState;

/**
 * Health checks (plan P11.7) for a load balancer or an orchestrator:
 *
 * - **live** (`/health`): 200 while the server answers at all; when it stops answering, restart it.
 * - **ready** (`/health/ready`): 200 once every pool of workers has a member ready, 503 until then (or while a pool
 *   has none, after crashes); send it traffic only when ready. The answer says how many members of each pool are ready.
 *
 * An application run by `raphp` turns them on with `withHealth()`.
 */
final readonly class Health
{
    /**
     * @param (Closure(): array<string, array<string, WorkerState>>)|null $workerStates the workers' states, as
     *                                                                                 `$supervisor->states(...)`
     */
    public function __construct(private ?Closure $workerStates = null) {}

    public function live(Request $request): Response
    {
        return self::json(HttpStatus::OK, ['status' => 'live']);
    }

    public function ready(Request $request): Response
    {
        $pools = [];
        $ready = true;
        foreach ($this->workerStates === null ? [] : ($this->workerStates)() as $pool => $members) {
            $up = \count(array_filter($members, static fn(WorkerState $state): bool => $state === WorkerState::Ready));
            $pools[$pool] = ['ready' => $up, 'members' => \count($members)];
            $ready = $ready && $up > 0;
        }

        return self::json($ready ? HttpStatus::OK : HttpStatus::SERVICE_UNAVAILABLE, ['status' => $ready ? 'ready' : 'not ready', 'workers' => (object) $pools]);
    }

    /** @param array<string, mixed> $body */
    private static function json(int $status, array $body): Response
    {
        return new Response($status, ['content-type' => 'application/json', 'cache-control' => 'no-store'], json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
    }
}
