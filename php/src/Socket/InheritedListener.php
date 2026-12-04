<?php

declare(strict_types=1);

namespace Raphp\Socket;

/**
 * A listening socket this process inherited from the one that started it, on a descriptor (plan P10.5): every process
 * given the same listener accepts connections from it (the way to share a port where `SO_REUSEPORT` does not spread
 * the load, as on macOS).
 */
final class InheritedListener
{
    private function __construct() {}

    /** @throws SocketException when the descriptor is not an inherited listening socket */
    public static function open(int $descriptor, ?ServerTlsContext $tls = null): ServerSocket
    {
        if ($descriptor < 3) {
            throw new SocketException("descriptor {$descriptor} is standard input, output or error, not a listener");
        }
        $resource = @fopen("php://fd/{$descriptor}", 'r+');
        if ($resource === false) {
            throw new SocketException("there is no descriptor {$descriptor} in this process");
        }
        $type = stream_get_meta_data($resource)['stream_type'];
        if (!in_array($type, ['tcp_socket', 'tcp_socket/ssl', 'unix_socket'], true) || @stream_socket_get_name($resource, true) !== false) {
            fclose($resource);

            throw new SocketException("descriptor {$descriptor} is not a listening socket (it is a {$type}, or a connected one)");
        }

        return new ResourceServerSocket($resource, $tls);
    }
}
