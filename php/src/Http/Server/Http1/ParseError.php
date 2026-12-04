<?php

declare(strict_types=1);

namespace Raphp\Http\Server\Http1;

/**
 * A request the server will not take: the status to answer with and why. The connection is closed after the answer.
 *
 * @internal
 */
final readonly class ParseError
{
    public function __construct(public int $status, public string $reason) {}
}
