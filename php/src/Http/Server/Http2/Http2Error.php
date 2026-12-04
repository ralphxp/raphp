<?php

declare(strict_types=1);

namespace Raphp\Http\Server\Http2;

/**
 * A connection error (RFC 9113 5.4.1): the connection ends with GOAWAY and this code; or, with a stream, a stream
 * error (5.4.2): only that stream ends, with RST_STREAM.
 *
 * @internal
 */
final class Http2Error extends \RuntimeException
{
    public function __construct(public readonly int $errorCode, string $message, public readonly ?int $stream = null)
    {
        parent::__construct($message);
    }
}
