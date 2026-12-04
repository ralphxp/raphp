<?php

declare(strict_types=1);

namespace Raphp\Http\Server;

use Raphp\Stream\StreamException;

/**
 * The client did something the server will not take: a body over its limit, a malformed chunk, or it went away while
 * its body was read. The server answers it (a 413, a 400) or drops the connection; a handler need not catch it.
 */
final class ClientException extends StreamException
{
    public function __construct(private readonly Client $client, string $message, private readonly int $status = 400, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function getClient(): Client
    {
        return $this->client;
    }

    /** The status to answer with, when an answer can still be sent. */
    public function getStatus(): int
    {
        return $this->status;
    }
}
