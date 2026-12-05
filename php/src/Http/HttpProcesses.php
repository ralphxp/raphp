<?php

declare(strict_types=1);

namespace Raphp\Http;

use LogicException;
use Psr\Log\LoggerInterface;
use Raphp\Network\Network;
use Raphp\Network\SocketNetwork;
use Raphp\Process\ProcessSpawner;
use Raphp\Rpc\HandlerRegistry;
use Raphp\Rpc\RpcRequest;
use Raphp\Socket\InternetAddress;
use Raphp\Socket\ResourceServerSocket;
use Raphp\Socket\ServerSocket;
use Raphp\Supervisor\RestartPolicy;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;

/**
 * Several HTTP server processes on one port (plan P10.5, D96), started by the master like workers: each is this
 * program again, run as an {@see HttpProcess}, serving the same routes.
 *
 * - **Sharing the port:** with `SO_REUSEPORT` on Linux, where the system spreads the connections; elsewhere the master
 *   listens once and every process accepts from that listener, inherited on descriptor 4 (macOS does not spread with
 *   `SO_REUSEPORT`).
 * - **A crashed process is replaced** by its generation's supervisor, with the restart policy given.
 * - **`reload()`** starts a new generation, waits until all of it listens, then stops the old one: it stops accepting
 *   and finishes the requests it has. No request is dropped.
 * - **The compute workers stay the master's:** a process's call to a pool goes through the master
 *   ({@see MasterCalls}); there is one set of them.
 * - **What is per process:** in-memory sessions (use a storage that the processes share, or keep a client on one
 *   process), WebSocket connections, counters.
 */
final class HttpProcesses
{
    /** The method the master answers to relay a process's call to a compute pool. */
    public const string RELAY = 'raphp.http.relay';

    /** Tells a process where to listen: `fd:4` (an inherited listener) or the address to share by `SO_REUSEPORT`. */
    public const string ENV = 'RAPHP_HTTP_LISTEN';

    private ?Supervisor $current = null;

    private int $generation = 0;

    private ?ServerSocket $listener = null;

    private string $resolved = '';

    /**
     * @param list<string> $command the program to run as an HTTP process (`SelfCommand` gives this one)
     * @param string $address `tcp://host:port` (a port of 0 takes a free one)
     * @param ?Supervisor $workers the compute pools the processes may call through the master
     * @param ?bool $reusePort true: share by `SO_REUSEPORT` (Linux only: elsewhere the system gives every connection to one
     *                         listener); false: by an inherited listener; null: the first on Linux
     *
     * @throws \InvalidArgumentException for a count out of range, an address that is not TCP, or `SO_REUSEPORT` off Linux
     */
    public function __construct(
        private readonly ProcessSpawner $spawner,
        private readonly LoggerInterface $logger,
        private readonly array $command,
        private readonly string $address,
        private readonly int $processes,
        private readonly ?Supervisor $workers = null,
        private readonly ?bool $reusePort = null,
        private readonly RestartPolicy $restart = new RestartPolicy(initialDelay: 0.2),
        private readonly float $grace = 5.0,
        private readonly Network $network = new SocketNetwork(),
    ) {
        if ($processes < 1 || $processes > WorkerDefinition::MAX_POOL) {
            throw new \InvalidArgumentException('the HTTP processes are 1 to ' . WorkerDefinition::MAX_POOL);
        }
        if (!str_starts_with($address, 'tcp://')) {
            throw new \InvalidArgumentException('several HTTP processes share a TCP address (tcp://host:port)');
        }
        if ($reusePort === true && PHP_OS_FAMILY !== 'Linux') {
            // macOS lets several sockets bind with it but sends every connection to one of them (plan P10.13)
            throw new \InvalidArgumentException('SO_REUSEPORT spreads connections only on Linux: leave reusePort null, or pass false for an inherited listener');
        }
        if (PHP_OS_FAMILY === 'Windows' && $processes > 1) {
            // PHP cannot hand a socket to a child there, and SO_REUSEPORT does not spread: the way is decided with
            // numbers on a Windows runner (plan P10.5, 3bg). Until then one process serves.
            throw new \InvalidArgumentException('several HTTP processes are not available on Windows yet: use one');
        }
    }

    /** Starts the first generation; returns once every process listens. */
    public function start(): void
    {
        if ($this->current !== null) {
            throw new LogicException('the HTTP processes have started already');
        }
        $this->current = $this->generation();
    }

    /** Replaces every process: the new ones first, then the old ones stop, finishing their requests. */
    public function reload(): void
    {
        $old = $this->current ?? throw new LogicException('start the HTTP processes before reloading them');
        $this->current = $this->generation();
        $old->stop($this->grace);
    }

    public function stop(): void
    {
        $this->current?->stop($this->grace);
        $this->current = null;
        $this->listener?->close();
        $this->listener = null;
    }

    /** The address the processes serve (with the port chosen for `:0`). */
    public function address(): string
    {
        return $this->resolved;
    }

    /** @return list<int> the pids of the processes of the current generation */
    public function pids(): array
    {
        return array_values($this->current?->pids('http') ?? []);
    }

    private function generation(): Supervisor
    {
        $reusePort = $this->reusePort ?? PHP_OS_FAMILY === 'Linux';
        $inherit = [];
        if ($reusePort) {
            $this->resolved = $this->resolved !== '' ? $this->resolved : $this->freePort();
            $listen = "tcp://{$this->resolved}";
        } else {
            $this->listener ??= $this->network->listen($this->address, 1024);
            $this->resolved = (string) $this->listener->getAddress();
            $resource = $this->listener instanceof ResourceServerSocket ? $this->listener->getResource() : null;
            if ($resource === null) {
                throw new LogicException('the shared listener has no resource to hand on');
            }
            $inherit = [4 => $resource];
            $listen = 'fd:4';
        }
        $relay = new HandlerRegistry();
        $workers = $this->workers;
        $relay->register(self::RELAY, static function (RpcRequest $request) use ($workers): mixed {
            if ($workers === null) {
                throw new LogicException('this master has no compute workers to relay to');
            }
            $pool = $request->params['pool'] ?? null;
            $method = $request->params['method'] ?? null;
            $params = $request->params['params'] ?? [];
            $timeout = $request->params['timeout'] ?? null;
            if (!is_string($pool) || !is_string($method) || !is_array($params) || !(is_float($timeout) || is_int($timeout) || $timeout === null)) {
                throw new \InvalidArgumentException('a relayed call names a pool and a method, with its parameters');
            }

            /** @var array<string, mixed> $params */
            return $workers->call($pool, $method, $params, $timeout === null ? null : (float) $timeout);
        });
        $supervisor = new Supervisor($this->spawner, $this->logger);
        $supervisor->register(new WorkerDefinition(
            'http',
            $this->command,
            pool: $this->processes,
            restart: $this->restart,
            handler: $relay,
            environment: [self::ENV => $listen],
            inherit: $inherit,
            shutdownGrace: $this->grace,
        ));
        $supervisor->start();
        $supervisor->awaitReady('http');
        $this->logger->info('HTTP processes ready', ['generation' => ++$this->generation, 'processes' => $this->processes, 'address' => $this->resolved, 'sharing' => $reusePort ? 'SO_REUSEPORT' : 'inherited listener']);

        return $supervisor;
    }

    /** The address with its port: a free one for `:0` (taken and given back at once, then shared by the processes). */
    private function freePort(): string
    {
        $probe = $this->network->listen($this->address, 1, reusePort: true);
        $address = $probe->getAddress();
        $probe->close();
        if (!$address instanceof InternetAddress) {
            throw new LogicException('a TCP listener without an internet address');
        }

        return $address->toString();
    }
}
