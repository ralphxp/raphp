<?php

declare(strict_types=1);

namespace Raphp\Core\App;

use Closure;
use Raphp\Supervisor\RestartPolicy;
use Raphp\Supervisor\WorkerDefinition;

/**
 * A pool of workers an application declares with {@see AppBuilder::withWorkers()}: the master starts `$pool` copies of
 * the program in the worker role, and each one registers its handlers with `$handlers`, whose first parameter is the
 * {@see \Raphp\Rpc\HandlerRegistry} (the others come from the container).
 *
 * ```php
 * new AppWorker('passwords', static function (HandlerRegistry $handlers): void {
 *     (new SodiumPasswordHasher())->register($handlers);
 * }, pool: 2)
 * ```
 */
final readonly class AppWorker
{
    /**
     * @param Closure(\Raphp\Rpc\HandlerRegistry, mixed...): void $handlers
     *
     * @throws \InvalidArgumentException when the name or the pool is not valid
     */
    public function __construct(
        public string $name,
        public Closure $handlers,
        public int $pool = 1,
        public RestartPolicy $restart = new RestartPolicy(),
    ) {
        new WorkerDefinition($name, ['-'], $pool); // the same rules as the supervisor's
    }
}
