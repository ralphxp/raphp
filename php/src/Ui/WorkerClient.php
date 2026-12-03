<?php

declare(strict_types=1);

namespace Raphp\Ui;

use Closure;
use InvalidArgumentException;
use Raphp\Async\Cancellation;
use Raphp\Error\RpcException;
use Raphp\Supervisor\Supervisor;

/**
 * Calls one supervised worker from UI code (FRAMEWORK 8.2): a handler awaits the result, and progress reports
 * arrive while it waits.
 *
 * ```php
 * $found = $this->files->call('files.scan', ['path' => $path], onProgress: fn (array $p) => $state->update(progress: $p['done'] / $p['total']));
 * ```
 *
 * `onProgress` runs on the connection's read loop, so it must be quick: updating the screen's state is (the render
 * happens later, once per turn). If it throws, the failure is logged and the call goes on.
 */
final readonly class WorkerClient
{
    public function __construct(
        private Supervisor $supervisor,
        private string $worker,
    ) {}

    /**
     * @param array<array-key, mixed> $params
     * @param (Closure(array<array-key, mixed>): mixed)|null $onProgress called with each progress report's fields
     * @param float|null $timeout seconds to wait for the answer once a worker has the call; null waits without limit
     *
     * @throws RpcException when the call fails (the worker's error, a timeout, a crash, no worker ready); cancelling
     *                      it through `$cancellation` throws `RequestCancelledException` (`E_CANCELLED`), not Amp's
     *                      `CancelledException`
     * @throws InvalidArgumentException when the supervisor has no worker of this name
     */
    public function call(string $method, array $params = [], ?Closure $onProgress = null, ?float $timeout = null, ?Cancellation $cancellation = null): mixed
    {
        $progress = $onProgress === null ? null : static function (array $fields) use ($onProgress): void {
            $onProgress($fields);
        };

        return $this->supervisor->call($this->worker, $method, $params, $timeout, $progress, $cancellation);
    }

    /** The worker this client calls. */
    public function worker(): string
    {
        return $this->worker;
    }
}
