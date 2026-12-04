<?php

declare(strict_types=1);

namespace Raphp\Socket;

/** A second `accept()` or `receive()` while the first still waits: a programming error. */
final class PendingAcceptError extends \Error
{
    public function __construct(string $what = 'accept()')
    {
        parent::__construct("another {$what} of this socket is still waiting: one at a time");
    }
}
