<?php

declare(strict_types=1);

namespace Raphp\Http;

use InvalidArgumentException;
use League\Uri\Contracts\UriException;
use League\Uri\QueryString;
use League\Uri\Uri;
use Raphp\Error\Text;

/**
 * URL helpers (plan P8.1) over league/uri (RFC 3986), for what is easy to get wrong by hand: resolving a link
 * against the page it is on, adding query parameters with the right escaping, and the origin to compare with an
 * `Origin` header. For anything more, use `League\Uri\Uri` itself; the HTTP client takes its URLs.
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
        return self::parse($base)->resolve(self::parse($reference))->toString();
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
        $pairs = array_values(array_filter(QueryString::parse($uri->getQuery()), static fn(array $pair): bool => !array_key_exists($pair[0], $parameters)));
        foreach ($parameters as $name => $value) {
            if ($value !== null) {
                $pairs[] = [(string) $name, is_bool($value) ? ($value ? '1' : '0') : (string) $value];
            }
        }

        return $uri->withQuery(QueryString::build($pairs))->toString();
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

    /** @throws InvalidArgumentException */
    private static function parse(string $url): Uri
    {
        try {
            return Uri::new($url);
        } catch (UriException $error) {
            throw new InvalidArgumentException('"' . Text::truncate(addcslashes($url, "\0..\37\177\""), 200) . '" is not a valid URL: ' . $error->getMessage(), 0, $error);
        }
    }
}
