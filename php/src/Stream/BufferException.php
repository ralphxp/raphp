<?php

declare(strict_types=1);

namespace Raphp\Stream;

/** {@see buffer()} read more than its limit; what it had read is kept. */
final class BufferException extends StreamException
{
    public function __construct(private readonly string $buffer, string $message)
    {
        parent::__construct($message);
    }

    /** What was read before the limit was passed. */
    public function getBuffer(): string
    {
        return $this->buffer;
    }
}
