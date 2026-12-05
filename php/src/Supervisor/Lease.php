<?php

declare(strict_types=1);

namespace Raphp\Supervisor;

use Closure;
use Raphp\Async\Cancellation;
use Raphp\Error\RpcException;
use Raphp\Error\WorkerUnavailableException;
use Raphp\Supervisor\Internal\Member;

/**
 * One member of a pool, held for one caller's run of calls (plan P11.2, D102): a database transaction must reach the
 * same connection from `BEGIN` to `COMMIT`. Taken with {@see Supervisor::lease()}; while it is held, no other call is
 * routed to that member, and a drain, a recycling or a stop waits for it to end.
 *
 * Give it back with {@see self::release()} (a `finally`), or let it go: it is given back when it is destroyed. If the
 * process ends while it is held, its calls fail with `WorkerUnavailableException` from then on; a new process does not
 * take its place in the lease.
 */
final class Lease
{
    private bool $released = false;

    /** @internal made by {@see Supervisor::lease()} */
    public function __construct(
        private readonly Member $member,
        private readonly int $incarnation,
    ) {}

    public function __destruct()
    {
        $this->release();
    }

    /** The member held, such as `db-2`. */
    public function worker(): string
    {
        return $this->member->name;
    }

    /**
     * Calls a method on the held member, as {@see Supervisor::call()} does on any.
     *
     * @param array<array-key, mixed> $params
     * @param (Closure(array<array-key, mixed>, string): void)|null $onProgress
     *
     * @throws RpcException when the call fails; `WorkerUnavailableException` once the lease is released or its process
     *                      has ended
     */
    public function call(string $method, array $params = [], ?float $timeout = null, ?Closure $onProgress = null, ?Cancellation $cancellation = null): mixed
    {
        if ($this->released) {
            throw new WorkerUnavailableException("the lease of \"{$this->member->name}\" was released");
        }
        $peer = $this->member->peer();
        if ($peer === null || !$this->member->holds($this->incarnation)) {
            throw new WorkerUnavailableException("the leased worker \"{$this->member->name}\" has ended");
        }
        $incarnation = $this->member->begin();
        try {
            return $peer->call($method, $params, $timeout, $onProgress, $cancellation);
        } finally {
            $this->member->finish($incarnation);
        }
    }

    /** Gives the member back to the pool. Calling it again does nothing. */
    public function release(): void
    {
        if ($this->released) {
            return;
        }
        $this->released = true;
        $this->member->unlease($this->incarnation);
    }
}
