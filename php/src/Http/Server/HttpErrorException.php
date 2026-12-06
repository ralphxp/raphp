<?php

declare(strict_types=1);

namespace Raphp\Http\Server;

/** Thrown by a handler to answer with an error status: the server's error page for it is sent. */
class HttpErrorException extends \Exception
{
    /** @var array<non-empty-string, string> */
    private readonly array $headers;

    /**
     * @param array<string, string> $headers headers for the answer, such as `retry-after` for a 429 or `allow` for a
     *                                       405 (names in any case)
     */
    public function __construct(private readonly int $status, private readonly ?string $reason = null, ?\Throwable $previous = null, array $headers = [])
    {
        $lower = [];
        foreach ($headers as $name => $value) {
            if ($name === '') {
                throw new \InvalidArgumentException('a header has a name');
            }
            $lower[strtolower($name)] = $value;
        }
        $this->headers = $lower;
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

    /** @return array<non-empty-string, string> the answer's headers, by lower-case name */
    public function getHeaders(): array
    {
        return $this->headers;
    }
}
