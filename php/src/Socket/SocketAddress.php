<?php

declare(strict_types=1);

namespace Raphp\Socket;

/** Where a socket is: an internet address and port, or a Unix socket's path. Its string form is what `tcp://` or `unix://` take. */
interface SocketAddress extends \Stringable
{
    public function toString(): string;
}
