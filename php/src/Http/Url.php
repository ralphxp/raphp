<?php

declare(strict_types=1);

namespace Raphp\Http;

use InvalidArgumentException;
use Raphp\Error\Text;

/**
 * URL helpers (plan P8.1) over {@see Uri} (RFC 3986; league/uri until P10.8), for what is easy to get wrong by hand:
 * resolving a link against the page it is on, adding query parameters with the right escaping, and the origin to
 * compare with an `Origin` header. For anything more, use {@see Uri} itself.
 */
final class Url
{
    private function __construct() {}

    /**
     * `$reference` resolved against `$base` (RFC 3986 section 5): `resolve('https://a.example/x/y', '../z?q')` is
     * `https://a.example/z?q`; an absolute reference is returned normalized.
     *
     * @throws InvalidArgumentException when either is not a valid URL or reference
     */
    public static function resolve(string $base, string $reference): string
    {
        return (string) self::parse($base)->resolve(self::parse($reference));
    }

    /**
     * The URL with these query parameters set: each replaces every parameter of that name already there, the others
     * stay, in order. A value of null removes the name. Escaped as RFC 3986 (`%20` for a space).
     *
     * @param array<array-key, string|int|float|bool|null> $parameters (a numeric name is an int key in PHP)
     *
     * @throws InvalidArgumentException when the URL is not valid
     */
    public static function withQuery(string $url, array $parameters): string
    {
        $uri = self::parse($url);
        $pairs = array_values(array_filter(self::pairs($uri->getQuery()), static fn(array $pair): bool => !array_key_exists($pair[0], $parameters)));
        foreach ($parameters as $name => $value) {
            if ($value !== null) {
                $pairs[] = [(string) $name, is_bool($value) ? ($value ? '1' : '0') : (string) $value];
            }
        }

        $query = implode('&', array_map(static fn(array $pair): string => rawurlencode($pair[0]) . ($pair[1] === null ? '' : '=' . rawurlencode($pair[1])), $pairs));

        return (string) $uri->withQuery($query);
    }

    /**
     * The URL's origin as a browser sends it in `Origin`: scheme, host and a port that is not the default
     * (`https://example.org`, `http://localhost:8080`). Null for a URL that has none (`file:`, `data:`).
     *
     * @throws InvalidArgumentException when the URL is not valid
     */
    public static function origin(string $url): ?string
    {
        return self::parse($url)->getOrigin();
    }

    /**
     * A query's name and value pairs, decoded, in order; a name without `=` has the value null.
     *
     * @return list<array{string, ?string}>
     */
    private static function pairs(string $query): array
    {
        if ($query === '') {
            return [];
        }

        return array_map(static function (string $pair): array {
            $equals = strpos($pair, '=');

            return $equals === false ? [rawurldecode($pair), null] : [rawurldecode(substr($pair, 0, $equals)), rawurldecode(substr($pair, $equals + 1))];
        }, explode('&', $query));
    }

    /** @throws InvalidArgumentException */
    private static function parse(string $url): Uri
    {
        try {
            return Uri::parse($url);
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException('"' . Text::truncate(addcslashes($url, "\0..\37\177\""), 200) . '" is not a valid URL: ' . $error->getMessage(), 0, $error);
        }
    }
}
