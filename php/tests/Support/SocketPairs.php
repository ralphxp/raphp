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
        if (PHP_OS_FAMILY === 'Windows') {
            // Windows grows a loopback socket's buffers to many megabytes on its own, and a test of back-pressure
            // would then never see a write wait. Buffers set by hand are not grown.
            foreach ($sockets as $stream) {
                $socket = socket_import_stream($stream);
                if ($socket !== false) {
                    socket_set_option($socket, SOL_SOCKET, SO_SNDBUF, 65_536);
                    socket_set_option($socket, SOL_SOCKET, SO_RCVBUF, 65_536);
                }
            }
        }

        return [$sockets[0], $sockets[1]];
    }
}
