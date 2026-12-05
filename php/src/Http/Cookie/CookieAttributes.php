<?php

declare(strict_types=1);

namespace Raphp\Http\Cookie;

/**
 * The attributes of a `set-cookie` line (plan P10.11, in place of Amp's), changed by `with…` methods that return a copy.
 * {@see self::default()} is HttpOnly and nothing else; {@see self::empty()} has nothing at all.
 */
final readonly class CookieAttributes implements \Stringable
{
    public const string SAMESITE_NONE = 'None';

    public const string SAMESITE_LAX = 'Lax';

    public const string SAMESITE_STRICT = 'Strict';

    private function __construct(
        private string $path = '',
        private string $domain = '',
        private ?int $maxAge = null,
        private ?\DateTimeImmutable $expiry = null,
        private bool $secure = false,
        private bool $httpOnly = true,
        private ?string $sameSite = null,
    ) {}

    /** HttpOnly, and nothing else. */
    public static function default(): self
    {
        return new self();
    }

    /** No attribute at all. */
    public static function empty(): self
    {
        return new self(httpOnly: false);
    }

    /** @throws InvalidCookieException for a path with a control character or a semicolon */
    public function withPath(string $path): self
    {
        return clone($this, ['path' => self::attributeValue('path', $path)]);
    }

    /** @throws InvalidCookieException for a domain with a control character or a semicolon */
    public function withDomain(string $domain): self
    {
        return clone($this, ['domain' => self::attributeValue('domain', $domain)]);
    }

    /**
     * @param string $sameSite None, Lax or Strict, in any case
     *
     * @throws InvalidCookieException for anything else
     */
    public function withSameSite(string $sameSite): self
    {
        $normalized = ucfirst(strtolower($sameSite));
        if (!in_array($normalized, [self::SAMESITE_NONE, self::SAMESITE_LAX, self::SAMESITE_STRICT], true)) {
            throw new InvalidCookieException("invalid SameSite attribute: '{$sameSite}'");
        }

        return clone($this, ['sameSite' => $normalized]);
    }

    public function withoutSameSite(): self
    {
        return clone($this, ['sameSite' => null]);
    }

    /** @param int $maxAge seconds; 0 or less tells the browser to drop the cookie now */
    public function withMaxAge(int $maxAge): self
    {
        return clone($this, ['maxAge' => $maxAge]);
    }

    public function withoutMaxAge(): self
    {
        return clone($this, ['maxAge' => null]);
    }

    public function withExpiry(\DateTimeInterface $expiry): self
    {
        return clone($this, ['expiry' => \DateTimeImmutable::createFromInterface($expiry)]);
    }

    public function withoutExpiry(): self
    {
        return clone($this, ['expiry' => null]);
    }

    public function withSecure(): self
    {
        return clone($this, ['secure' => true]);
    }

    public function withoutSecure(): self
    {
        return clone($this, ['secure' => false]);
    }

    public function withHttpOnly(): self
    {
        return clone($this, ['httpOnly' => true]);
    }

    public function withoutHttpOnly(): self
    {
        return clone($this, ['httpOnly' => false]);
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getDomain(): string
    {
        return $this->domain;
    }

    public function getMaxAge(): ?int
    {
        return $this->maxAge;
    }

    public function getExpiry(): ?\DateTimeImmutable
    {
        return $this->expiry;
    }

    public function isSecure(): bool
    {
        return $this->secure;
    }

    public function isHttpOnly(): bool
    {
        return $this->httpOnly;
    }

    public function getSameSite(): ?string
    {
        return $this->sameSite;
    }

    /** @return string the attributes as they follow `name=value` in a `set-cookie` line, each after `; ` */
    public function toString(): string
    {
        $line = '';
        if ($this->expiry !== null) {
            $line .= '; Expires=' . gmdate('D, d M Y H:i:s', $this->expiry->getTimestamp()) . ' GMT';
        }
        if ($this->maxAge !== null) {
            $line .= '; Max-Age=' . $this->maxAge;
        }
        if ($this->path !== '') {
            $line .= '; Path=' . $this->path;
        }
        if ($this->domain !== '') {
            $line .= '; Domain=' . $this->domain;
        }
        if ($this->secure) {
            $line .= '; Secure';
        }
        if ($this->httpOnly) {
            $line .= '; HttpOnly';
        }
        if ($this->sameSite !== null) {
            $line .= '; SameSite=' . $this->sameSite;
        }

        return $line;
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    private static function attributeValue(string $what, string $value): string
    {
        if (preg_match('/[\x00-\x1F\x7F;]/', $value) === 1) {
            throw new InvalidCookieException("invalid cookie {$what}: a control character or ';' in '{$value}'");
        }

        return $value;
    }
}
