<?php

declare(strict_types=1);

namespace Raphp\Http\Client\Internal;

/**
 * The connection ended before any byte of an answer came. On a kept-alive connection taken from the pool this is
 * what a server closing it just before it was used looks like; such a request may be sent once more on a new one.
 *
 * @internal
 */
final class NoResponse extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $notSent, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
