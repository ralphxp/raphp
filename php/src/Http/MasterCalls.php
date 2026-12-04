<?php

declare(strict_types=1);

namespace Raphp\Http;

use Raphp\Rpc\RpcPeer;

/**
 * Calls to the master's compute pools from an HTTP process (plan P10.5, D96): each is relayed by the master, as if the
 * master had made it (`Supervisor::call()` there: the same pools, routing and restarts).
 */
final readonly class MasterCalls
{
    public function __construct(private RpcPeer $master) {}

    /**
     * @param array<string, mixed> $params
     *
     * @throws \Raphp\Error\RpcException when the worker or the relay fails
     */
    public function call(string $pool, string $method, array $params = [], ?float $timeout = null): mixed
    {
        return $this->master->call(HttpProcesses::RELAY, ['pool' => $pool, 'method' => $method, 'params' => $params, 'timeout' => $timeout], $timeout === null ? null : $timeout + 1.0);
    }
}
