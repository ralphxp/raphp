<?php

declare(strict_types=1);

namespace Raphp\Http\Server\Internal;

use Psr\Http\Message\UriInterface;

/**
 * The URI of a request as the server received it: a PSR-7 URI built from the parts the parser has already checked,
 * without parsing a whole URL string again (that cost about 26 µs a request with league/uri, P10.4f). The `with...()`
 * methods return changed copies, as PSR-7 has it.
 *
 * @internal
 */
final class RequestUri implements UriInterface
{
    private function __construct(
        private string $scheme,
        private string $host,
        private ?int $port,
        private string $path,
        private string $query,
        private string $fragment = '',
        private string $userInfo = '',
    ) {}

    /**
     * The URI of an origin-form request target (`/path?query`) on the host the `Host` header names; null when the
     * host is not a valid `host[:port]`.
     */
    public static function fromTarget(string $scheme, string $hostHeader, string $target): ?self
    {
        if (preg_match('/\A(\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9\-._~%!$&\'()*+,;=]*)(?::(\d{1,5}))?\z/', $hostHeader, $match) !== 1 || $match[1] === '') {
            return null;
        }
        $port = isset($match[2]) ? (int) $match[2] : null;
        if ($port !== null && $port > 65535) {
            return null;
        }
        if ($port === ($scheme === 'https' ? 443 : 80)) {
            $port = null;
        }
        $question = strpos($target, '?');
        $path = $question === false ? $target : substr($target, 0, $question);
        $query = $question === false ? '' : substr($target, $question + 1);
        if (str_contains($target, '#')) {
            return null; // a fragment is never sent to a server
        }

        return new self($scheme, strtolower($match[1]), $port, $path, $query);
    }

    public function getScheme(): string
    {
        return $this->scheme;
    }

    public function getAuthority(): string
    {
        if ($this->host === '') {
            return '';
        }

        return ($this->userInfo === '' ? '' : "{$this->userInfo}@") . $this->host . ($this->port === null ? '' : ":{$this->port}");
    }

    public function getUserInfo(): string
    {
        return $this->userInfo;
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function getPort(): ?int
    {
        return $this->port;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getQuery(): string
    {
        return $this->query;
    }

    public function getFragment(): string
    {
        return $this->fragment;
    }

    public function withScheme(string $scheme): UriInterface
    {
        $clone = clone $this;
        $clone->scheme = strtolower($scheme);

        return $clone;
    }

    public function withUserInfo(string $user, ?string $password = null): UriInterface
    {
        $clone = clone $this;
        $clone->userInfo = $user . ($password === null || $password === '' ? '' : ":{$password}");

        return $clone;
    }

    public function withHost(string $host): UriInterface
    {
        $clone = clone $this;
        $clone->host = strtolower($host);

        return $clone;
    }

    public function withPort(?int $port): UriInterface
    {
        if ($port !== null && ($port < 0 || $port > 65535)) {
            throw new \InvalidArgumentException("a port is 0 to 65535, not {$port}");
        }
        $clone = clone $this;
        $clone->port = $port;

        return $clone;
    }

    public function withPath(string $path): UriInterface
    {
        $clone = clone $this;
        $clone->path = $path;

        return $clone;
    }

    public function withQuery(string $query): UriInterface
    {
        $clone = clone $this;
        $clone->query = ltrim($query, '?');

        return $clone;
    }

    public function withFragment(string $fragment): UriInterface
    {
        $clone = clone $this;
        $clone->fragment = ltrim($fragment, '#');

        return $clone;
    }

    public function __toString(): string
    {
        $authority = $this->getAuthority();

        return ($this->scheme === '' ? '' : "{$this->scheme}:") . ($authority === '' ? '' : "//{$authority}") . $this->path
            . ($this->query === '' ? '' : "?{$this->query}") . ($this->fragment === '' ? '' : "#{$this->fragment}");
    }
}
