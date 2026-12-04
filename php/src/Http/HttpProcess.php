<?php

declare(strict_types=1);

namespace Raphp\Http;

use Closure;
use Psr\Log\LoggerInterface;
use Raphp\Rpc\HandlerRegistry;
use Raphp\Rpc\RpcPeer;
use Raphp\Socket\InheritedListener;
use Raphp\Socket\ServerTlsContext;
use Raphp\Worker\WorkerArguments;
use Raphp\Worker\WorkerRuntime;

/**
 * The side of an HTTP process started by {@see HttpProcesses} (plan P10.5): it listens where the master says, serves
 * until the master ends it, then stops accepting and finishes its requests.
 *
 * ```php
 * if (HttpProcess::isOne()) {
 *     $server = new HttpServer($logger);   // the same routes as ever
 *     exit(HttpProcess::run($server, WorkerArguments::parse($argv), $logger, function (MasterCalls $master) {
 *         // keep $master for the routes that call the compute pools
 *     }));
 * }
 * ```
 */
final class HttpProcess
{
    private function __construct() {}

    /** Whether this process was started as an HTTP process. */
    public static function isOne(): bool
    {
        $listen = getenv(HttpProcesses::ENV);

        return is_string($listen) && $listen !== '';
    }

    /**
     * Serves until the master ends this process; returns the exit code.
     *
     * @param ?Closure(MasterCalls): void $onMaster given the way to call the master's compute pools, once connected
     */
    public static function run(HttpServer $server, WorkerArguments $arguments, LoggerInterface $logger, ?Closure $onMaster = null, ?ServerTlsContext $tls = null): int
    {
        $listen = (string) getenv(HttpProcesses::ENV);
        if (str_starts_with($listen, 'fd:')) {
            $server->adopt(InheritedListener::open((int) substr($listen, 3), $tls), $tls !== null);
        } else {
            $server->expose($listen, $tls, reusePort: true);
        }
        $server->start(); // listening before the handshake: the master counts this process ready once it can serve

        try {
            return (new WorkerRuntime($logger))->run($arguments, new HandlerRegistry(), $onMaster === null ? null : static function (RpcPeer $peer) use ($onMaster): void {
                $onMaster(new MasterCalls($peer));
            });
        } finally {
            $server->stop(); // no new connection; the requests in progress are answered
        }
    }
}
