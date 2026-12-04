<?php

declare(strict_types=1);

namespace Raphp\Stream;

/** A second `read()` while the first is still waiting: a stream has one reader at a time. A programming error. */
final class PendingReadError extends \Error
{
    public function __construct()
    {
        parent::__construct('another read() of this stream is still waiting: a stream has one reader at a time');
    }
}
