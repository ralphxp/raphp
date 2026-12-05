<?php

declare(strict_types=1);

namespace Raphp\Tests\Support;

/**
 * Two connected stream sockets for a test (plan P10.13): a Unix pair where there is one, a loopback TCP pair on
 * Windows, where PHP's `stream_socket_pair()` offers only `STREAM_PF_INET`.
 */
final class SocketPairs
{
    private function __construct() {}

    /**
     * @return array{resource, resource}
     *
     * @throws \RuntimeException when the system gives none
     */
    public static function create(): array
    {
        $domain = PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX;
        $sockets = stream_socket_pair($domain, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($sockets === false) {
            throw new \RuntimeException('no socket pair');
        }

        return [$sockets[0], $sockets[1]];
    }
}
