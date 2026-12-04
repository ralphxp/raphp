<?php

declare(strict_types=1);

namespace Raphp\Http\Server;

/** Thrown by a handler to answer with an error status: the server's error page for it is sent. */
class HttpErrorException extends \Exception
{
    public function __construct(private readonly int $status, private readonly ?string $reason = null, ?\Throwable $previous = null)
    {
        if ($status < 400 || $status > 599) {
            throw new \InvalidArgumentException("an error status is 400 to 599, not {$status}");
        }
        parent::__construct('Error ' . $status . ($reason === null ? '' : ": {$reason}"), $status, $previous);
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }
}
