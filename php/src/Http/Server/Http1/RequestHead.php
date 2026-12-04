<?php

declare(strict_types=1);

namespace Raphp\Http\Server\Http1;

/**
 * The head of a request as the parser read it: nothing is resolved yet (the target is as sent).
 *
 * @internal
 */
final readonly class RequestHead
{
    /**
     * @param list<array{string, string}> $headers name and value, in order, the names as sent
     * @param ?int $contentLength the body's length; null with a chunked body or none
     */
    public function __construct(
        public string $method,
        public string $target,
        public string $version,
        public array $headers,
        public bool $chunked,
        public ?int $contentLength,
    ) {}

    public function hasBody(): bool
    {
        return $this->chunked || ($this->contentLength ?? 0) > 0;
    }
}
