<?php

declare(strict_types=1);

namespace Raphp\Http\Client\Internal;

/** @internal where reading one response body has got to */
final class BodyState
{
    public bool $done = false;

    /** Body bytes handed out so far. */
    public int $received = 0;

    /** Bytes left of the current chunk; -1 for its CRLF. */
    public int $chunk = 0;

    /**
     * @param string $mode none, length, chunked or close
     * @param int $remaining body bytes still to come, for a length
     * @param bool $tooLarge the content-length is over the limit
     */
    public function __construct(public readonly string $mode, public int $remaining, public readonly bool $tooLarge) {}
}
