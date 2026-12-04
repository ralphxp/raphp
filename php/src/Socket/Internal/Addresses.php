<?php

declare(strict_types=1);

namespace Raphp\Socket\Internal;

use Raphp\Socket\InternetAddress;
use Raphp\Socket\SocketAddress;
use Raphp\Socket\UnixAddress;

/** @internal */
final class Addresses
{
    /** @param resource $resource */
    public static function of($resource, bool $remote): SocketAddress
    {
        $name = @stream_socket_get_name($resource, $remote);
        $unix = str_starts_with(stream_get_meta_data($resource)['stream_type'], 'unix');
        if ($unix || $name === false || $name === '' || $name[0] === '/' || $name[0] === "\0") {
            return new UnixAddress($name === false ? '' : $name);
        }

        return InternetAddress::fromString($name);
    }
}
