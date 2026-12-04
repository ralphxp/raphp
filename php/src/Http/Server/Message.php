<?php

declare(strict_types=1);

namespace Raphp\Http\Server;

/**
 * The headers of a request or a response. Names are case-insensitive (`getHeaders()` gives them in lowercase); a name
 * may have several values, kept in order. A name must be an HTTP token, and a value may not hold CR, LF or NUL: what
 * would split one header into two (header injection) is refused when it is set, not when it is sent.
 */
abstract class Message
{
    /** @var array<string, list<string>> lowercase name => values */
    private array $headers = [];

    /** @return array<string, list<string>> lowercase name => values */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /** @return list<string> every value of the header, in order; none when it is missing */
    public function getHeaderArray(string $name): array
    {
        return $this->headers[strtolower($name)] ?? [];
    }

    /** The header's first value; null when it is missing. */
    public function getHeader(string $name): ?string
    {
        return $this->headers[strtolower($name)][0] ?? null;
    }

    public function hasHeader(string $name): bool
    {
        return isset($this->headers[strtolower($name)]);
    }

    /**
     * Replaces the header's values.
     *
     * @param string|list<string> $value
     *
     * @throws \InvalidArgumentException when the name or a value is not valid in a header
     */
    public function setHeader(string $name, string|array $value): void
    {
        $values = self::values($name, $value);
        if ($values === []) {
            unset($this->headers[strtolower($name)]);

            return;
        }
        $this->headers[strtolower($name)] = $values;
    }

    /**
     * Adds values to the header's.
     *
     * @param string|list<string> $value
     *
     * @throws \InvalidArgumentException when the name or a value is not valid in a header
     */
    public function addHeader(string $name, string|array $value): void
    {
        $values = self::values($name, $value);
        if ($values !== []) {
            $this->headers[strtolower($name)] = [...$this->headers[strtolower($name)] ?? [], ...$values];
        }
    }

    public function removeHeader(string $name): void
    {
        unset($this->headers[strtolower($name)]);
    }

    /**
     * Replaces every header.
     *
     * @param array<string, string|list<string>> $headers
     *
     * @throws \InvalidArgumentException when a name or a value is not valid in a header
     */
    public function setHeaders(array $headers): void
    {
        $this->headers = [];
        foreach ($headers as $name => $value) {
            $this->addHeader($name, $value);
        }
    }

    /**
     * Sets headers the HTTP parser has already checked, without checking them again.
     *
     * @internal for the server core
     *
     * @param array<string, list<string>> $headers lowercase name => values
     */
    public function setCheckedHeaders(array $headers): void
    {
        $this->headers = $headers;
    }

    /**
     * @param string|list<string> $value
     *
     * @return list<string>
     */
    private static function values(string $name, string|array $value): array
    {
        if (preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/', $name) !== 1) {
            throw new \InvalidArgumentException('a header name is a token of letters, digits and !#$%&\'*+.^_`|~-, not "' . addcslashes($name, "\0..\37\177") . '"');
        }
        $values = is_string($value) ? [$value] : $value;
        foreach ($values as $one) {
            if (strpbrk($one, "\r\n\0") !== false) {
                throw new \InvalidArgumentException("the value of the header {$name} holds CR, LF or NUL");
            }
        }

        return $values;
    }
}
