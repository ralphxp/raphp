<?php

declare(strict_types=1);

namespace Raphp\Http;

use InvalidArgumentException;

/**
 * What a client can make the HTTP server hold or wait for (plan P7.2). A body over `bodyBytes` is answered 413 as soon
 * as it passes the limit, without being read whole; headers over `headerBytes` are answered 431.
 */
final readonly class ServerLimits
{
    /**
     * @param int $bodyBytes largest request body read (Amp's default is 128 KiB; this is mine)
     * @param int $headerBytes largest request head
     * @param int $streamTimeout seconds a request's body or a response's sending may stall
     * @param int $connectionTimeout seconds an idle keep-alive connection is kept
     * @param int $connections connections at once, for the whole server
     * @param int $connectionsPerIp connections at once from one address (localhost is not limited)
     * @param int $concurrentRequests requests handled at once
     *
     * @throws InvalidArgumentException when a limit is below 1
     */
    public function __construct(
        public int $bodyBytes = 1024 * 1024,
        public int $headerBytes = 32 * 1024,
        public int $streamTimeout = 15,
        public int $connectionTimeout = 60,
        public int $connections = 1000,
        public int $connectionsPerIp = 10,
        public int $concurrentRequests = 1000,
        public bool $compression = true,
    ) {
        foreach (['bodyBytes' => $bodyBytes, 'headerBytes' => $headerBytes, 'streamTimeout' => $streamTimeout, 'connectionTimeout' => $connectionTimeout, 'connections' => $connections, 'connectionsPerIp' => $connectionsPerIp, 'concurrentRequests' => $concurrentRequests] as $name => $value) {
            if ($value < 1) {
                throw new InvalidArgumentException("ServerLimits: {$name} must be at least 1");
            }
        }
    }
}
