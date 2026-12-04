<?php

declare(strict_types=1);

namespace Raphp\Http\Client;

use Raphp\Http\Server\Message;

/**
 * A response from {@see \Raphp\Http\HttpClient} (plan P10.9; Amp's `Response` before, with the same names): it is
 * returned once the headers have arrived, and its body is read as it comes ({@see ResponseBody}).
 */
final class Response extends Message
{
    /**
     * @internal made by the client
     *
     * @param array<string, list<string>> $headers lowercase names, checked
     */
    public function __construct(
        private readonly string $protocolVersion,
        private readonly int $status,
        private readonly string $reason,
        array $headers,
        private readonly ResponseBody $body,
        private readonly Request $request,
        private readonly ?self $previous = null,
    ) {
        $this->setCheckedHeaders($headers);
    }

    public function getProtocolVersion(): string
    {
        return $this->protocolVersion;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function getBody(): ResponseBody
    {
        return $this->body;
    }

    /** The request this answers: after redirects, the last one (its URL the one that answered). */
    public function getRequest(): Request
    {
        return $this->request;
    }

    /** The redirect that led here, if one did (its body already read and dropped). */
    public function getPreviousResponse(): ?self
    {
        return $this->previous;
    }

    /** @internal for the client's redirects */
    public function withPrevious(?self $previous): self
    {
        return new self($this->protocolVersion, $this->status, $this->reason, $this->getHeaders(), $this->body, $this->request, $previous);
    }
}
