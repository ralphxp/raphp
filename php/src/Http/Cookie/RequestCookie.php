<?php

declare(strict_types=1);

namespace Raphp\Http\Cookie;

/**
 * A cookie the client sent: a name and a value (plan P10.11, in place of Amp's). The name is an RFC 6265 token, the
 * value cookie-octets (no space, quote, comma, semicolon or backslash).
 */
final readonly class RequestCookie implements \Stringable
{
    /** @throws InvalidCookieException for a name or value that cannot be a cookie's */
    public function __construct(public string $name, public string $value = '')
    {
        CookieSyntax::check($name, $value);
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getValue(): string
    {
        return $this->value;
    }

    /** @return string `name=value`, as in a `cookie` line */
    public function toString(): string
    {
        return $this->name . '=' . $this->value;
    }

    public function __toString(): string
    {
        return $this->toString();
    }
}
