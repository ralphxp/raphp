<?php

declare(strict_types=1);

namespace Raphp\Http;

use InvalidArgumentException;
use League\Uri\Http as HttpUri;
use LogicException;

/**
 * URLs of named routes (plan P9.5), from {@see HttpServer::urls()}. Parameters and query values may be any text; they
 * are encoded so that the route receives them unchanged.
 *
 * ```php
 * $server->route('GET', '/users/{id}', $showUser, name: 'user');
 * $urls = $server->urls(base: 'https://example.org');
 * $urls->path('user', ['id' => 42], ['tab' => 'posts']);   // /users/42?tab=posts
 * $urls->absolute('user', ['id' => 42]);                  // https://example.org/users/42
 * ```
 */
final readonly class UrlGenerator
{
    private ?string $base;

    /**
     * @internal made by {@see HttpServer::urls()}
     *
     * @throws InvalidArgumentException when the base is not an http or https address without a query or fragment
     */
    public function __construct(private Router $router, ?string $base = null, private ?UrlSigner $signer = null)
    {
        if ($base !== null) {
            try {
                $uri = HttpUri::new($base);
            } catch (\Throwable) {
                $uri = null;
            }
            if ($uri === null || !in_array(strtolower($uri->getScheme()), ['http', 'https'], true) || $uri->getHost() === ''
                || $uri->getQuery() !== '' || $uri->getFragment() !== '') {
                throw new InvalidArgumentException("a base URL is http:// or https://, a host and perhaps a path, not \"{$base}\"");
            }
            $base = rtrim($base, '/');
        }
        $this->base = $base;
    }

    /**
     * The path of a named route, with a query: `/users/42?tab=posts`. In the query, a list repeats its key (`tag=a&tag=b`,
     * read back with `getQueryParameterArray('tag')`), null is left out, and true and false are 1 and 0.
     *
     * @param array<string, string|int> $parameters one for each `{name}` of the route's pattern
     * @param array<string, mixed> $query checked: text, numbers, booleans, null, or lists of those
     *
     * @throws InvalidArgumentException when there is no such route, a parameter is missing, empty or unknown, or a
     *                                  query value is not one of those
     */
    public function path(string $name, array $parameters = [], array $query = []): string
    {
        $path = $this->router->path($name, $parameters);
        $pairs = [];
        foreach ($query as $key => $value) {
            foreach (is_array($value) && array_is_list($value) ? $value : [$value] as $item) {
                if ($item === null && !is_array($value)) {
                    continue;
                }
                if (!is_scalar($item)) {
                    throw new InvalidArgumentException("the query value \"{$key}\" is text, a number, true or false, or a list of them");
                }
                $pairs[] = rawurlencode($key) . '=' . rawurlencode(is_bool($item) ? ($item ? '1' : '0') : (string) $item);
            }
        }

        return $pairs === [] ? $path : $path . '?' . implode('&', $pairs);
    }

    /**
     * The full URL of a named route, from the base: `https://example.org/users/42`.
     *
     * @param array<string, string|int> $parameters
     * @param array<string, mixed> $query checked: text, numbers, booleans, null, or lists of those
     *
     * @throws LogicException when no base was given
     * @throws InvalidArgumentException as for {@see self::path()}
     */
    public function absolute(string $name, array $parameters = [], array $query = []): string
    {
        if ($this->base === null) {
            throw new LogicException('absolute URLs need a base: $server->urls(base: \'https://example.org\')');
        }

        return $this->base . $this->path($name, $parameters, $query);
    }

    /**
     * A URL that works only as given and only for `$seconds`: a download link, an e-mail confirmation. Its route must
     * be guarded by {@see UrlSigner::protect()}. Absolute when a base was given, a path otherwise.
     *
     * @param array<string, string|int> $parameters
     * @param array<string, mixed> $query checked: text, numbers, booleans, null, or lists of those
     *
     * @throws LogicException when no signer was given
     * @throws InvalidArgumentException as for {@see self::path()}, or when the query uses `expires` or `signature`
     */
    public function signed(string $name, array $parameters = [], array $query = [], int $seconds = 3600): string
    {
        if ($this->signer === null) {
            throw new LogicException('signed URLs need a signer: $server->urls(signer: new UrlSigner([$key]))');
        }
        $signed = $this->signer->sign($this->path($name, $parameters, $query), $seconds);

        return ($this->base ?? '') . $signed;
    }
}
