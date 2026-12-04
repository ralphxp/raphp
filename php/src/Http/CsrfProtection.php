<?php

declare(strict_types=1);

namespace Raphp\Http;

use Amp\Http\HttpStatus;
use Closure;
use InvalidArgumentException;
use League\Uri\Http as HttpUri;
use Raphp\Http\Server\HttpErrorException;
use Raphp\Http\Server\Middleware;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;

/**
 * Protection against cross-site request forgery (plan P9.4): another site making a visitor's browser send a form to
 * yours, with the visitor's cookies. A middleware that lets safe requests (GET, HEAD, OPTIONS, TRACE) through and
 * checks every other one twice:
 *
 * - the **origin**: the browser's `Origin` header (or else `Referer`) must be this site or one you trust;
 * - a **token** from the visitor's session, sent back in the `_csrf` form field or the `X-CSRF-Token` header.
 *
 * A request that fails either check is answered 403. Add it after {@see Sessions} (the token lives in the session):
 *
 * ```php
 * $server->addMiddleware(new Sessions());
 * $server->addMiddleware(new CsrfProtection(forms: $forms));
 * // in a page with a form:
 * $html .= CsrfProtection::field($request);   // <input type="hidden" name="_csrf" value="...">
 * ```
 *
 * The token is masked afresh each time it is given out, so a compressed page does not reveal it (BREACH).
 */
final readonly class CsrfProtection implements Middleware
{
    /** The form field that carries the token. */
    public const string FIELD = '_csrf';

    /** The header that carries the token (for scripts). */
    public const string HEADER = 'x-csrf-token';

    /** Where the token's secret lives in the session; remove it to give the session a new token (done at login). */
    public const string KEY = "\0raphp.csrf";

    private const int BYTES = 32;

    private const array SAFE = ['GET', 'HEAD', 'OPTIONS', 'TRACE'];

    /** @var list<string> */
    private array $trusted;

    private FormReader $forms;

    /**
     * @param list<string> $trustedOrigins other origins allowed to send requests, such as `https://example.org` when a
     *                                     proxy in front ends TLS and the server itself sees `http`
     * @param FormReader|null $forms the reader used when the token must be found in a form; pass the one your handlers
     *                               use, so its limits and upload folder apply (the form is read once)
     * @param (Closure(Request): bool)|null $exempt requests to let through unchecked, by your own rule (an API that
     *                                              no browser calls with cookies, for example); null: none
     *
     * @throws InvalidArgumentException when a trusted origin is not `scheme://host[:port]`
     */
    public function __construct(
        array $trustedOrigins = [],
        ?FormReader $forms = null,
        private ?Closure $exempt = null,
    ) {
        $trusted = [];
        foreach ($trustedOrigins as $origin) {
            $normal = self::origin($origin);
            if ($normal === null || $normal !== rtrim(strtolower($origin), '/')) {
                throw new InvalidArgumentException("a trusted origin is scheme://host or scheme://host:port, not \"{$origin}\"");
            }
            $trusted[] = $normal;
        }
        $this->trusted = $trusted;
        $this->forms = $forms ?? new FormReader();
    }

    /**
     * The token to put in a form or give to a script: the session's token, masked afresh. Starts a session (and its
     * cookie) when the visitor has none.
     *
     * @throws \LogicException when there is no {@see Sessions} middleware
     */
    public static function token(Request $request): string
    {
        $secret = self::secret(Session::of($request), true);
        assert($secret !== null);
        $mask = random_bytes(self::BYTES);

        return sodium_bin2base64($mask . ($secret ^ $mask), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    /** A hidden form input carrying the token: `<input type="hidden" name="_csrf" value="...">`. */
    public static function field(Request $request): string
    {
        return '<input type="hidden" name="' . self::FIELD . '" value="' . self::token($request) . '">';
    }

    public function handleRequest(Request $request, RequestHandler $requestHandler): Response
    {
        if (in_array($request->getMethod(), self::SAFE, true) || ($this->exempt !== null && ($this->exempt)($request))) {
            return $requestHandler->handleRequest($request);
        }
        try {
            $refusal = $this->originRefusal($request) ?? $this->tokenRefusal($request);
        } catch (HttpErrorException $error) {
            // a form that cannot be read (413, 400): answered the way the server answers one in a handler
            return new Response($error->getStatus(), ['content-type' => 'text/plain; charset=utf-8'], ($error->getReason() ?? HttpStatus::getReason($error->getStatus())) . "\n");
        }
        if ($refusal !== null) {
            return new Response(HttpStatus::FORBIDDEN, ['content-type' => 'text/plain; charset=utf-8'], "CSRF check failed: {$refusal}\n");
        }

        return $requestHandler->handleRequest($request);
    }

    private function originRefusal(Request $request): ?string
    {
        $sent = $request->getHeader('origin');
        $what = 'origin';
        if ($sent === null) {
            $sent = $request->getHeader('referer');
            $what = 'referrer';
        }
        if ($sent === null) {
            return null; // neither (some privacy settings strip both): the token decides
        }
        $origin = self::origin($sent);
        if ($origin === null) {
            return "the request's {$what} is not a web address";
        }
        $uri = $request->getUri();
        $own = self::origin($uri->getScheme() . '://' . $uri->getAuthority());
        if ($origin === $own || in_array($origin, $this->trusted, true)) {
            return null;
        }

        return "the request comes from {$origin}";
    }

    private function tokenRefusal(Request $request): ?string
    {
        $sent = $request->getHeader(self::HEADER);
        if ($sent === null) {
            try {
                $sent = $this->forms->read($request)->value(self::FIELD);
            } catch (HttpErrorException $error) {
                if ($error->getStatus() !== HttpStatus::UNSUPPORTED_MEDIA_TYPE) {
                    throw $error;
                }
                // not a form, and no header: no token
            }
        }
        if ($sent === null || $sent === '') {
            return 'no token (send it in the _csrf field or the X-CSRF-Token header)';
        }
        $secret = self::secret(Session::of($request), false);
        try {
            $bytes = sodium_base642bin($sent, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (\SodiumException) {
            $bytes = '';
        }
        if ($secret === null || strlen($bytes) !== 2 * self::BYTES
            || !hash_equals($secret, substr($bytes, 0, self::BYTES) ^ substr($bytes, self::BYTES))) {
            return 'the token does not match this session';
        }

        return null;
    }

    /** The session's secret token; made when `$create` and there is none. */
    private static function secret(Session $session, bool $create): ?string
    {
        $secret = $session->get(self::KEY);
        if (is_string($secret) && strlen($secret) === self::BYTES) {
            return $secret;
        }
        if (!$create) {
            return null;
        }
        $secret = random_bytes(self::BYTES);
        $session->set(self::KEY, $secret);

        return $secret;
    }

    /** `scheme://host[:port]` of a URL, in lower case and without the default port; null when it has no such part. */
    private static function origin(string $url): ?string
    {
        try {
            $uri = HttpUri::new($url);
        } catch (\Throwable) {
            return null;
        }
        $scheme = strtolower($uri->getScheme());
        $host = strtolower($uri->getHost());
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }
        $port = $uri->getPort();
        $default = $scheme === 'https' ? 443 : 80;

        return "{$scheme}://{$host}" . ($port === null || $port === $default ? '' : ":{$port}");
    }
}
