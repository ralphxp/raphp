<?php

declare(strict_types=1);

namespace Raphp\Http;

use InvalidArgumentException;
use Psr\Http\Message\UriInterface;

/**
 * A URI (RFC 3986), as PSR-7 has it (plan P10.8, in place of league/uri): {@see self::parse()} checks it, the
 * `with...()` methods return changed copies, {@see self::resolve()} resolves a reference against it (section 5.2),
 * and {@see self::getOrigin()} gives the origin a browser sends. The scheme and host are kept in lower case.
 *
 * Non-ASCII characters are taken as they are in the host (an internationalised name is not converted to punycode)
 * and must be percent-encoded elsewhere; spaces and control characters are refused everywhere.
 */
final class Uri implements UriInterface
{
    private const array DEFAULT_PORTS = ['http' => 80, 'https' => 443, 'ws' => 80, 'wss' => 443, 'ftp' => 21];

    private function __construct(
        private string $scheme = '',
        private string $userInfo = '',
        private ?string $host = null,
        private ?int $port = null,
        private string $path = '',
        private ?string $query = null,
        private ?string $fragment = null,
    ) {}

    /**
     * @throws InvalidArgumentException when `$uri` is not a URI or a relative reference
     */
    public static function parse(string $uri): self
    {
        if (preg_match('/[\x00-\x20\x7F]/', $uri) === 1) {
            throw new InvalidArgumentException('it holds a space or a control character');
        }
        // RFC 3986 appendix B
        preg_match('~\A(?:([^:/?#]+):)?(?://([^/?#]*))?([^?#]*)(?:\?([^#]*))?(?:#(.*))?\z~s', $uri, $m, PREG_UNMATCHED_AS_NULL);
        [, $scheme, $authority, $path, $query, $fragment] = $m + [null, null, null, '', null, null];
        if ($scheme !== null && preg_match('/\A[A-Za-z][A-Za-z0-9+.\-]*\z/', $scheme) !== 1) {
            throw new InvalidArgumentException("the scheme {$scheme} is not valid");
        }
        $result = new self(strtolower($scheme ?? ''), '', null, null, $path, $query, $fragment);
        if ($authority !== null) {
            $at = strrpos($authority, '@');
            $result->userInfo = $at === false ? '' : substr($authority, 0, $at);
            $hostPort = $at === false ? $authority : substr($authority, $at + 1);
            if (preg_match('/\A(\[[^\]]*\]|[^:\[\]]*)(?::(\d*))?\z/', $hostPort, $hp) !== 1) {
                throw new InvalidArgumentException('its host and port are not valid');
            }
            $result->host = self::host($hp[1]);
            $result->port = ($hp[2] ?? '') === '' ? null : self::port((int) $hp[2]);
            if (preg_match('/\A(?:[A-Za-z0-9\-._~!$&\'()*+,;=:]|%[0-9A-Fa-f]{2})*\z/', $result->userInfo) !== 1) {
                throw new InvalidArgumentException('its user information is not valid');
            }
        }
        foreach (['path' => $result->path, 'query' => $result->query ?? '', 'fragment' => $result->fragment ?? ''] as $part => $text) {
            if (preg_match('/%(?![0-9A-Fa-f]{2})/', $text) === 1) {
                throw new InvalidArgumentException("its {$part} holds a % that is not an escape");
            }
        }

        return $result;
    }

    /** `$reference` resolved against this URI (RFC 3986 section 5.2.2), dot segments removed. */
    public function resolve(UriInterface|string $reference): self
    {
        $r = $reference instanceof self ? $reference : self::parse((string) $reference);
        $t = new self();
        if ($r->scheme !== '') {
            [$t->scheme, $t->userInfo, $t->host, $t->port, $t->path, $t->query] = [$r->scheme, $r->userInfo, $r->host, $r->port, self::removeDots($r->path), $r->query];
        } else {
            if ($r->host !== null) {
                [$t->userInfo, $t->host, $t->port, $t->path, $t->query] = [$r->userInfo, $r->host, $r->port, self::removeDots($r->path), $r->query];
            } else {
                if ($r->path === '') {
                    $t->path = $this->path;
                    $t->query = $r->query ?? $this->query;
                } else {
                    $t->path = self::removeDots(str_starts_with($r->path, '/') ? $r->path : $this->merge($r->path));
                    $t->query = $r->query;
                }
                [$t->userInfo, $t->host, $t->port] = [$this->userInfo, $this->host, $this->port];
            }
            $t->scheme = $this->scheme;
        }
        $t->fragment = $r->fragment;

        return $t;
    }

    /**
     * The origin a browser sends in `Origin` (`https://example.org`, `http://localhost:8080`): scheme, host and a
     * port that is not the scheme's default. Null for a scheme without one (`file:`, `data:`, `mailto:`).
     */
    public function getOrigin(): ?string
    {
        if (!array_key_exists($this->scheme, self::DEFAULT_PORTS) || $this->host === null || $this->host === '') {
            return null;
        }

        return "{$this->scheme}://{$this->host}" . ($this->getPort() === null ? '' : ":{$this->port}");
    }

    public function getScheme(): string
    {
        return $this->scheme;
    }

    public function getAuthority(): string
    {
        if ($this->host === null) {
            return '';
        }
        $port = $this->getPort();

        return ($this->userInfo === '' ? '' : "{$this->userInfo}@") . $this->host . ($port === null ? '' : ":{$port}");
    }

    public function getUserInfo(): string
    {
        return $this->userInfo;
    }

    public function getHost(): string
    {
        return $this->host ?? '';
    }

    /** The port, or null when there is none or it is the scheme's default (as PSR-7 has it). */
    public function getPort(): ?int
    {
        return $this->port !== null && $this->port === (self::DEFAULT_PORTS[$this->scheme] ?? null) ? null : $this->port;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getQuery(): string
    {
        return $this->query ?? '';
    }

    public function getFragment(): string
    {
        return $this->fragment ?? '';
    }

    public function withScheme(string $scheme): self
    {
        if ($scheme !== '' && preg_match('/\A[A-Za-z][A-Za-z0-9+.\-]*\z/', $scheme) !== 1) {
            throw new InvalidArgumentException("the scheme {$scheme} is not valid");
        }
        $clone = clone $this;
        $clone->scheme = strtolower($scheme);

        return $clone;
    }

    public function withUserInfo(string $user, ?string $password = null): self
    {
        $clone = clone $this;
        $clone->userInfo = $user === '' ? '' : $user . ($password === null || $password === '' ? '' : ":{$password}");

        return $clone;
    }

    public function withHost(string $host): self
    {
        $clone = clone $this;
        $clone->host = self::host($host);

        return $clone;
    }

    public function withPort(?int $port): self
    {
        $clone = clone $this;
        $clone->port = $port === null ? null : self::port($port);

        return $clone;
    }

    public function withPath(string $path): self
    {
        $clone = clone $this;
        $clone->path = $path;

        return $clone;
    }

    public function withQuery(string $query): self
    {
        $clone = clone $this;
        $clone->query = $query === '' ? null : ltrim($query, '?');

        return $clone;
    }

    public function withFragment(string $fragment): self
    {
        $clone = clone $this;
        $clone->fragment = $fragment === '' ? null : ltrim($fragment, '#');

        return $clone;
    }

    public function __toString(): string
    {
        $out = $this->scheme === '' ? '' : "{$this->scheme}:";
        if ($this->host !== null) {
            $out .= '//' . $this->getAuthority();
        }
        $path = $this->path;
        if ($this->host !== null && $path !== '' && !str_starts_with($path, '/')) {
            $path = "/{$path}";
        }

        return $out . $path . ($this->query === null ? '' : "?{$this->query}") . ($this->fragment === null ? '' : "#{$this->fragment}");
    }

    private static function host(string $host): string
    {
        if (str_starts_with($host, '[')) {
            $inside = substr($host, 1, -1);
            if (!str_ends_with($host, ']') || (filter_var($inside, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false && preg_match('/\Av[0-9A-Fa-f]+\.[A-Za-z0-9\-._~!$&\'()*+,;=:]+\z/', $inside) !== 1)) {
                throw new InvalidArgumentException("the host {$host} is not a valid IP literal");
            }

            return strtolower($host);
        }
        if (preg_match('/\A(?:[A-Za-z0-9\-._~!$&\'()*+,;=\x80-\xFF]|%[0-9A-Fa-f]{2})*\z/', $host) !== 1) {
            throw new InvalidArgumentException("the host {$host} is not valid");
        }

        return strtolower($host);
    }

    private static function port(int $port): int
    {
        if ($port < 0 || $port > 65535) {
            throw new InvalidArgumentException("a port is 0 to 65535, not {$port}");
        }

        return $port;
    }

    /** RFC 3986 section 5.2.3. */
    private function merge(string $path): string
    {
        if ($this->host !== null && $this->path === '') {
            return "/{$path}";
        }
        $slash = strrpos($this->path, '/');

        return ($slash === false ? '' : substr($this->path, 0, $slash + 1)) . $path;
    }

    /** RFC 3986 section 5.2.4. */
    private static function removeDots(string $path): string
    {
        if (!str_contains($path, '.')) {
            return $path;
        }
        $out = [];
        $segments = explode('/', $path);
        $last = count($segments) - 1;
        foreach ($segments as $i => $segment) {
            if ($segment === '.') {
                if ($i === $last) {
                    $out[] = '';
                }
            } elseif ($segment === '..') {
                array_pop($out); // above the root stays at the root: the slash is put back below
                if ($i === $last) {
                    $out[] = '';
                }
            } else {
                $out[] = $segment;
            }
        }
        $result = implode('/', $out);
        if (str_starts_with($path, '/') && !str_starts_with($result, '/')) {
            $result = "/{$result}";
        }

        return $result;
    }
}
