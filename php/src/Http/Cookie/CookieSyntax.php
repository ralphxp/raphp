<?php

declare(strict_types=1);

namespace Raphp\Http\Cookie;

/**
 * The RFC 6265 rules for a cookie's name (a token: no control, space or separator) and value (cookie-octets).
 *
 * @internal
 */
final class CookieSyntax
{
    private const string NAME = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/D';

    private const string VALUE = '/^[\x21\x23-\x2B\x2D-\x3A\x3C-\x5B\x5D-\x7E]*$/D';

    private function __construct() {}

    /** @throws InvalidCookieException */
    public static function check(string $name, string $value): void
    {
        if (preg_match(self::NAME, $name) !== 1) {
            throw new InvalidCookieException("invalid cookie name: '{$name}'");
        }
        if (preg_match(self::VALUE, $value) !== 1) {
            throw new InvalidCookieException("invalid cookie value: '{$value}'");
        }
    }
}
