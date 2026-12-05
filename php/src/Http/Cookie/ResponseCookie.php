<?php

declare(strict_types=1);

namespace Raphp\Http\Cookie;

/**
 * A cookie to set: a name, a value and its {@see CookieAttributes} (plan P10.11, in place of Amp's). Without
 * attributes it is HttpOnly and nothing else. `toString()` gives the `set-cookie` line.
 */
final readonly class ResponseCookie implements \Stringable
{
    public CookieAttributes $attributes;

    /** @throws InvalidCookieException for a name or value that cannot be a cookie's */
    public function __construct(public string $name, public string $value = '', ?CookieAttributes $attributes = null)
    {
        CookieSyntax::check($name, $value);
        $this->attributes = $attributes ?? CookieAttributes::default();
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function getAttributes(): CookieAttributes
    {
        return $this->attributes;
    }

    /** @throws InvalidCookieException */
    public function withValue(string $value): self
    {
        return new self($this->name, $value, $this->attributes);
    }

    public function withAttributes(CookieAttributes $attributes): self
    {
        return new self($this->name, $this->value, $attributes);
    }

    /** @return string the `set-cookie` line's value: `name=value` and the attributes */
    public function toString(): string
    {
        return $this->name . '=' . $this->value . $this->attributes->toString();
    }

    public function __toString(): string
    {
        return $this->toString();
    }
}
