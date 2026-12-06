<?php

declare(strict_types=1);

namespace Raphp\Http;

use InvalidArgumentException;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;

/**
 * Finds the handler for a request by its method and path (plan P7.2). Patterns are paths whose segments may be
 * `{name}`: `/files/{id}` matches `/files/42` with `id` = `42`. A path no route has is 404; a path with routes for
 * other methods is 405 with an `Allow` header. `HEAD` is answered by a `GET` route when there is no `HEAD` one.
 *
 * The path is split at its slashes first and each segment decoded after (plan P9.5), so a parameter may hold any
 * text, `/` included (sent as `%2F`), and an encoded slash never moves a segment boundary. A route may have a name,
 * for {@see self::path()} and {@see UrlGenerator}.
 */
final class Router implements RequestHandler
{
    /** The request attribute that holds the matched parameters. */
    public const string PARAMETERS = 'raphp.route.parameters';

    /** The request attribute that holds the pattern of the route that matched (`/notes/{id}`), for metrics (P11.7). */
    public const string ROUTE = 'raphp.route.pattern';

    /** The request attribute set when no route matched: the 404 or 405 is the router's own (error pages replace it). */
    public const string UNMATCHED = 'raphp.route.unmatched';

    /** @var list<array{method: string, pattern: string, segments: list<array{string, bool}>, handler: RequestHandler}> segments: [text, is a parameter] */
    private array $routes = [];

    /** @var array<string, int> route index by name */
    private array $names = [];

    /**
     * @param string|null $name a name to build its URL by ({@see self::path()}); unique
     *
     * @throws InvalidArgumentException when the method, the pattern or the name is not valid, or the route or the name
     *                                  exists already
     */
    public function add(string $method, string $pattern, RequestHandler $handler, ?string $name = null): void
    {
        if (preg_match('/\A[A-Z]{1,16}\z/', $method) !== 1) {
            throw new InvalidArgumentException("a route method is an upper-case HTTP method, not \"{$method}\"");
        }
        if (preg_match('#\A(/([A-Za-z0-9._~!$&\'()*+,;=:@%-]+|\{[A-Za-z_][A-Za-z0-9_]*\}))*/?\z#', $pattern) !== 1 || $pattern === '') {
            throw new InvalidArgumentException("a route pattern is a path from /, with {name} segments: \"{$pattern}\" is not");
        }
        if ($name !== null && preg_match('/\A[A-Za-z0-9_.:-]{1,100}\z/', $name) !== 1) {
            throw new InvalidArgumentException("a route name is letters, digits and _ . : -, not \"{$name}\"");
        }
        if ($name !== null && isset($this->names[$name])) {
            throw new InvalidArgumentException("there is already a route named \"{$name}\"");
        }

        $segments = [];
        $seen = [];
        foreach (explode('/', substr($pattern, 1)) as $part) {
            if (preg_match('/\A\{([A-Za-z_][A-Za-z0-9_]*)\}\z/', $part, $match) === 1) {
                if (in_array($match[1], $seen, true)) {
                    throw new InvalidArgumentException("a route pattern names \"{$match[1]}\" twice");
                }
                $seen[] = $match[1];
                $segments[] = [$match[1], true];
            } else {
                $segments[] = [rawurldecode($part), false];
            }
        }
        $shape = self::shape($segments);
        foreach ($this->routes as $route) {
            if ($route['method'] === $method && self::shape($route['segments']) === $shape) {
                throw new InvalidArgumentException("there is already a route {$method} {$pattern}");
            }
        }
        $this->routes[] = ['method' => $method, 'pattern' => $pattern, 'segments' => $segments, 'handler' => $handler];
        if ($name !== null) {
            $this->names[$name] = array_key_last($this->routes);
        }
    }

    /**
     * The routes, in the order they were added, with their names (plan P11.8: `raphp routes`).
     *
     * @return list<array{method: string, pattern: string, name: ?string}>
     */
    public function routes(): array
    {
        $names = array_flip($this->names);

        return array_map(static fn(array $route, int $index): array => ['method' => $route['method'], 'pattern' => $route['pattern'], 'name' => $names[$index] ?? null], $this->routes, array_keys($this->routes));
    }

    public function handleRequest(Request $request): Response
    {
        $raw = $request->getUri()->getPath();
        $path = array_map(rawurldecode(...), explode('/', substr($raw === '' ? '/' : $raw, 1)));
        $method = $request->getMethod();
        $allowed = [];

        foreach ([$method, $method === 'HEAD' ? 'GET' : null] as $wanted) {
            foreach ($this->routes as $route) {
                $parameters = self::match($route['segments'], $path);
                if ($parameters === null) {
                    continue;
                }
                if ($route['method'] !== $wanted) {
                    $allowed[$route['method']] = true;

                    continue;
                }
                $request->setAttribute(self::PARAMETERS, $parameters);
                $request->setAttribute(self::ROUTE, $route['pattern']);

                return $route['handler']->handleRequest($request);
            }
        }

        $request->setAttribute(self::UNMATCHED, true);
        if ($allowed === []) {
            return new Response(HttpStatus::NOT_FOUND, ['content-type' => 'text/plain; charset=utf-8'], "Not found\n");
        }
        $methods = array_keys($allowed);
        sort($methods);

        return new Response(HttpStatus::METHOD_NOT_ALLOWED, ['content-type' => 'text/plain; charset=utf-8', 'allow' => implode(', ', $methods)], "Method not allowed\n");
    }

    /**
     * The path of a named route with its parameters filled in, each encoded so that it comes back unchanged:
     * `path('file', ['id' => 'a b/c'])` for `/files/{id}` is `/files/a%20b%2Fc`.
     *
     * @param array<string, string|int> $parameters one for each `{name}` of the pattern, none other
     *
     * @throws InvalidArgumentException when there is no such route, or a parameter is missing, empty or unknown
     */
    public function path(string $name, array $parameters = []): string
    {
        $route = isset($this->names[$name]) ? $this->routes[$this->names[$name]] : throw new InvalidArgumentException("there is no route named \"{$name}\"");
        $parts = [];
        foreach ($route['segments'] as [$text, $isParameter]) {
            if (!$isParameter) {
                $parts[] = rawurlencode($text);

                continue;
            }
            $value = (string) ($parameters[$text] ?? throw new InvalidArgumentException("the route \"{$name}\" ({$route['pattern']}) needs the parameter \"{$text}\""));
            if ($value === '') {
                throw new InvalidArgumentException("the parameter \"{$text}\" of the route \"{$name}\" cannot be empty");
            }
            // `.` and `..` would be read as "this folder" and "the folder above" by every client: encode their dots
            $parts[] = $value === '.' || $value === '..' ? str_replace('.', '%2E', $value) : rawurlencode($value);
            unset($parameters[$text]);
        }
        if ($parameters !== []) {
            throw new InvalidArgumentException("the route \"{$name}\" ({$route['pattern']}) has no parameter \"" . implode('", "', array_keys($parameters)) . '": put it in the query');
        }

        return '/' . implode('/', $parts);
    }

    /**
     * The parameters of the route that matched this request (`/files/{id}` gives `['id' => '42']`).
     *
     * @return array<string, string>
     */
    public static function parameters(Request $request): array
    {
        if (!$request->hasAttribute(self::PARAMETERS)) {
            return [];
        }
        $parameters = $request->getAttribute(self::PARAMETERS);
        $clean = [];
        if (is_array($parameters)) {
            foreach ($parameters as $name => $value) {
                if (is_string($name) && is_string($value)) {
                    $clean[$name] = $value;
                }
            }
        }

        return $clean;
    }

    /**
     * @param list<array{string, bool}> $segments
     * @param list<string> $path the request's segments, decoded
     *
     * @return array<string, string>|null the parameters, or null when the path does not match
     */
    private static function match(array $segments, array $path): ?array
    {
        if (count($segments) !== count($path)) {
            return null;
        }
        $parameters = [];
        foreach ($segments as $i => [$text, $isParameter]) {
            if (!$isParameter) {
                if ($path[$i] !== $text) {
                    return null;
                }
            } elseif ($path[$i] === '') {
                return null;
            } else {
                $parameters[$text] = $path[$i];
            }
        }

        return $parameters;
    }

    /** @param list<array{string, bool}> $segments the pattern with its parameter names left out, to find duplicates */
    private static function shape(array $segments): string
    {
        return implode("\0/", array_map(static fn(array $segment): string => $segment[1] ? "\0{}" : $segment[0], $segments));
    }
}
