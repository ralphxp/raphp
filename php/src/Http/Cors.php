<?php

declare(strict_types=1);

namespace Raphp\Http;

use InvalidArgumentException;
use Raphp\Http\Internal\Origin;
use Raphp\Http\Server\HttpErrorException;
use Raphp\Http\Server\Middleware;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;

/**
 * Cross-origin resource sharing (plan P11.6): which other sites' pages may read your answers in the browser, by the
 * rules of the Fetch standard.
 *
 * ```php
 * $routes->middleware(new Cors(
 *     origins: ['https://app.example.com'],
 *     methods: ['GET', 'POST', 'DELETE'],
 *     headers: ['content-type', 'authorization'],
 *     credentials: true,   // cookies and Authorization: the origin is named in the answer, never `*`
 * ));
 * ```
 *
 * - A **preflight** (`OPTIONS` with `Origin` and `Access-Control-Request-Method`) is answered here, before routing:
 *   204 with what is allowed, kept by the browser for `$maxAge` seconds; 403 when the origin, the method or a header
 *   is not allowed. Your handlers never see it.
 * - Any other request with an allowed `Origin` gets `Access-Control-Allow-Origin` (and the other headers) on its
 *   answer. A request from an origin that is not allowed is still handled, without them, so the browser keeps the
 *   answer from the page. CORS decides what a page may read, not what may be sent: guard changes with
 *   {@see CsrfProtection} or tokens.
 * - `Vary: Origin` is added whenever the answer depends on the origin, so caches keep them apart.
 *
 * Add it before the middleware that refuses requests (CSRF, rate limits): their refusals ({@see HttpErrorException})
 * pass through it and get the CORS headers, so the page can read why.
 */
final readonly class Cors implements Middleware
{
    /** Methods a browser sends without asking first; they need not be listed. */
    private const array SAFELISTED_METHODS = ['GET', 'HEAD', 'POST'];

    /** @var list<string>|null allowed origins, normalised; null: any */
    private ?array $origins;

    /** @var list<string> */
    private array $methods;

    /** @var list<string>|null allowed request headers, lower case; null: any */
    private ?array $headers;

    /**
     * @param list<string> $origins the origins allowed, `scheme://host[:port]`, or `['*']` for any
     * @param list<string> $methods the methods allowed besides GET, HEAD and POST (which need no preflight); case
     *                              matters, as in HTTP: `PATCH`, not `patch`
     * @param list<string> $headers the request headers allowed besides the ones a browser always may send, or
     *                              `['*']` for any
     * @param list<string> $exposedHeaders response headers the page may read besides the simple ones
     *                                     (`x-request-id`, for example)
     * @param bool $credentials whether cookies and `Authorization` go with the requests; not with any origin (`*`)
     * @param int $maxAge how long a browser keeps a preflight's answer, in seconds (browsers cap it: 2 hours for
     *                    Chromium); 0: not kept
     *
     * @throws InvalidArgumentException when an origin is not `scheme://host[:port]`, a method or header name is not
     *                                  a token, or credentials go with any origin
     */
    public function __construct(
        array $origins,
        array $methods = ['GET', 'HEAD', 'POST'],
        array $headers = [],
        private array $exposedHeaders = [],
        private bool $credentials = false,
        private int $maxAge = 600,
    ) {
        if ($origins === []) {
            throw new InvalidArgumentException('CORS needs at least one origin, or [\'*\'] for any');
        }
        if ($origins === ['*']) {
            if ($credentials) {
                throw new InvalidArgumentException('credentials cannot go with any origin: any site could read what your users see; name the origins');
            }
            $this->origins = null;
        } else {
            $normal = [];
            foreach ($origins as $origin) {
                $parsed = Origin::of($origin);
                if ($parsed === null || $parsed !== rtrim(strtolower($origin), '/')) {
                    throw new InvalidArgumentException("an origin is scheme://host or scheme://host:port, not \"{$origin}\"");
                }
                $normal[] = $parsed;
            }
            $this->origins = $normal;
        }
        foreach ([...$methods, ...$headers, ...$exposedHeaders] as $token) {
            if (preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/', $token) !== 1) {
                throw new InvalidArgumentException("\"{$token}\" is not a method or header name");
            }
        }
        if (\in_array('*', $methods, true) || \in_array('*', $exposedHeaders, true)) {
            throw new InvalidArgumentException('name the methods and the exposed headers: `*` is only for origins and request headers');
        }
        if ($maxAge < 0) {
            throw new InvalidArgumentException('a preflight is kept 0 seconds or more');
        }
        $this->methods = array_values(array_unique($methods));
        $this->headers = $headers === ['*'] ? null : array_values(array_unique(array_map(strtolower(...), $headers)));
    }

    public function handleRequest(Request $request, RequestHandler $requestHandler): Response
    {
        $origin = $request->getHeader('origin');
        if ($origin === null) {
            $response = $requestHandler->handleRequest($request);
            $this->vary($response, 'origin');

            return $response;
        }
        $requestedMethod = $request->getHeader('access-control-request-method');
        if ($request->getMethod() === 'OPTIONS' && $requestedMethod !== null) {
            return $this->preflight($origin, $requestedMethod, $request->getHeader('access-control-request-headers') ?? '');
        }

        try {
            $response = $requestHandler->handleRequest($request);
        } catch (HttpErrorException $error) {
            // a refusal from further in (a rate limit, a CSRF check) becomes a page outside: it carries the headers, so
            // the page that sent the request can read why
            $headers = $this->origins === null ? [] : ['vary' => 'origin'];
            throw new HttpErrorException($error->getStatus(), $error->getReason(), $error, [...$error->getHeaders(), ...$headers, ...$this->allowHeaders($origin)]);
        }
        $this->vary($response, 'origin');
        foreach ($this->allowHeaders($origin) as $name => $value) {
            $response->setHeader($name, $value);
        }

        return $response;
    }

    /** @return array<non-empty-string, string> the headers that let the page of `$origin` read the answer; none for an origin not allowed */
    private function allowHeaders(string $origin): array
    {
        if (!$this->allows($origin)) {
            return [];
        }
        $headers = ['access-control-allow-origin' => $this->origins === null ? '*' : $origin]; // as the browser sent it: it compares strings
        if ($this->credentials) {
            $headers['access-control-allow-credentials'] = 'true';
        }
        if ($this->exposedHeaders !== []) {
            $headers['access-control-expose-headers'] = implode(', ', $this->exposedHeaders);
        }

        return $headers;
    }

    private function preflight(string $origin, string $method, string $requestedHeaders): Response
    {
        $response = new Response(HttpStatus::NO_CONTENT);
        $this->vary($response, 'origin', 'access-control-request-method', 'access-control-request-headers');
        $headers = array_values(array_filter(array_map(static fn(string $name): string => strtolower(trim($name)), explode(',', $requestedHeaders)), static fn(string $name): bool => $name !== ''));
        $refused = match (true) {
            !$this->allows($origin) => 'the origin is not allowed',
            !\in_array($method, [...self::SAFELISTED_METHODS, ...$this->methods], true) => "the method {$method} is not allowed",
            $this->headers !== null && array_diff($headers, $this->headers) !== [] => 'a header is not allowed: ' . implode(', ', array_diff($headers, $this->headers)),
            default => null,
        };
        if ($refused !== null) {
            $response->setStatus(HttpStatus::FORBIDDEN);
            $response->setHeader('content-type', 'text/plain; charset=utf-8');
            $response->setBody("CORS: {$refused}\n");

            return $response;
        }
        $response->setHeader('access-control-allow-origin', $this->origins === null ? '*' : $origin);
        if ($this->credentials) {
            $response->setHeader('access-control-allow-credentials', 'true');
        }
        $response->setHeader('access-control-allow-methods', implode(', ', array_values(array_unique([...$this->methods, $method]))));
        if ($headers !== []) {
            $response->setHeader('access-control-allow-headers', implode(', ', $headers)); // the ones asked for: `*` is not read with credentials
        }
        if ($this->maxAge > 0) {
            $response->setHeader('access-control-max-age', (string) $this->maxAge);
        }

        return $response;
    }

    private function allows(string $origin): bool
    {
        return $this->origins === null || \in_array(Origin::of($origin), $this->origins, true);
    }

    /** Adds names to `Vary`, keeping what is there. With any origin, the answer does not vary with it. */
    private function vary(Response $response, string ...$names): void
    {
        if ($this->origins === null) {
            $names = array_values(array_diff($names, ['origin']));
        }
        $present = array_map(static fn(string $name): string => strtolower(trim($name)), explode(',', implode(',', $response->getHeaderArray('vary'))));
        if (\in_array('*', $present, true)) {
            return;
        }
        $missing = array_diff($names, $present);
        if ($missing !== []) {
            $response->setHeader('vary', implode(', ', array_values(array_filter([...$response->getHeaderArray('vary'), ...$missing], static fn(string $value): bool => trim($value) !== ''))));
        }
    }
}
