<?php

declare(strict_types=1);

namespace Raphp\Auth;

use Amp\Http\HttpStatus;
use Amp\Http\Server\Middleware;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Socket\InternetAddress;
use Closure;
use LogicException;
use Raphp\Crypto\Crypto;
use Raphp\Http\CsrfProtection;
use Raphp\Http\Session;
use Raphp\Http\SessionException;

/**
 * Logging in and out, and who is logged in (plan P9.6). It works over {@see Session} (add the `Sessions` middleware)
 * and, for programs, over API tokens (`Authorization: Bearer`, see {@see ApiTokens}).
 *
 * ```php
 * $auth = new Authenticator($users, new WorkerPasswordHasher($supervisor));
 * $result = $auth->attempt($request, $form->value('email'), $form->value('password'));
 * $auth->user($request);                                   // the logged-in user, or null
 * $server->route('GET', '/account', $auth->protect($account, loginPath: '/login'));
 * ```
 *
 * - Passwords are checked by the {@see PasswordHasher}; give it a {@see WorkerPasswordHasher} so the server's loop
 *   never waits on the hash.
 * - An unknown login is checked against a dummy hash, so it takes as long as a wrong password and the answer does not
 *   tell which accounts exist.
 * - Logging in gives the session a new id (an id seen or planted earlier is worth nothing) and a new CSRF token.
 * - Failed logins are counted per account and per address by a {@see LoginThrottle}.
 */
final class Authenticator
{
    /** The session key that holds the logged-in user's {@see Authenticatable::authId()}. */
    public const string SESSION_KEY = "\0raphp.auth";

    private const string ATTRIBUTE = self::class;

    private ?string $dummyHash = null;

    /** @var Closure(Request): string */
    private readonly Closure $addressOf;

    /**
     * @param LoginThrottle|null $throttle counts failed logins; null turns throttling off
     * @param (Closure(Request): string)|null $addressOf the client's address for the throttle; by default the
     *                                                    connection's IP address (behind a proxy, read the proxy's
     *                                                    header instead, and only from your proxy)
     */
    public function __construct(
        private readonly UserProvider $users,
        private readonly PasswordHasher $passwords,
        private readonly ?LoginThrottle $throttle = new LoginThrottle(),
        ?Closure $addressOf = null,
    ) {
        $this->addressOf = $addressOf ?? static function (Request $request): string {
            $address = $request->getClient()->getRemoteAddress();

            return $address instanceof InternetAddress ? $address->getAddress() : $address->toString();
        };
    }

    /**
     * Checks a login and password and, when they match, logs the user in ({@see self::login()}). The same work is done
     * for an unknown login as for a wrong password. When the throttle refuses, the password is not checked.
     *
     * @throws LogicException when the request has no session (add the Sessions middleware)
     * @throws SessionException when the session is over its size limit
     */
    public function attempt(Request $request, string $login, string $password): LoginResult
    {
        $address = ($this->addressOf)($request);
        $wait = $this->throttle?->retryAfter($login, $address) ?? 0;
        if ($wait > 0) {
            return new LoginResult(false, retryAfter: $wait);
        }
        Session::of($request); // no session, no login: fail before the costly part

        // the same path for every failure: an unknown user or one without a password checks a dummy hash, made by
        // the first attempt whatever its login, so that not even the first answer tells whether the account exists
        $dummy = $this->dummyHash ??= $this->passwords->hash(Crypto::randomToken());
        $user = $this->users->findByLogin($login);
        $hash = $user?->passwordHash();
        $matches = $this->passwords->verify($hash ?? $dummy, $password);
        if (!$matches || $user === null || $hash === null) {
            $this->throttle?->failed($login, $address);

            return new LoginResult(false);
        }
        $this->throttle?->succeeded($login);
        $this->login($request, $user);

        return new LoginResult(true, $user);
    }

    /**
     * Logs a user in without a password: after signing up, or after another check of yours. The session gets a new id
     * and a new CSRF token.
     *
     * @throws LogicException when the request has no session
     * @throws SessionException when the session is over its size limit
     */
    public function login(Request $request, Authenticatable $user): void
    {
        $session = Session::of($request);
        $session->regenerate();
        $session->remove(CsrfProtection::KEY);
        $session->set(self::SESSION_KEY, $user->authId());
        $request->setAttribute(self::ATTRIBUTE, [$user]);
    }

    /** Logs out: the whole session ends, its cookie with it. Nothing happens when there is no session. */
    public function logout(Request $request): void
    {
        if ($request->hasAttribute(Session::class)) {
            Session::of($request)->clear();
        }
        $request->setAttribute(self::ATTRIBUTE, [null]);
    }

    /**
     * The user of this request, or null: from a bearer token when the request has an `Authorization: Bearer` header
     * (and the provider is a {@see TokenUserProvider}), from the session otherwise. Looked up once per request.
     */
    public function user(Request $request): ?Authenticatable
    {
        if ($request->hasAttribute(self::ATTRIBUTE)) {
            $known = $request->getAttribute(self::ATTRIBUTE);
            if (is_array($known) && ($known[0] ?? null) instanceof Authenticatable) {
                return $known[0];
            }
            if ($known === [null]) {
                return null;
            }
        }
        $user = $this->find($request);
        $request->setAttribute(self::ATTRIBUTE, [$user]);

        return $user;
    }

    /**
     * A handler that lets only logged-in users through to `$handler`. Others get a redirect to `$loginPath` (for
     * `GET` and `HEAD` without a token, when a path is given), with the page they wanted in `next`, or 401.
     *
     * @param RequestHandler|Closure(Request): Response $handler
     * @param string|null $loginPath the login page, a path on this site such as `/login`; null always answers 401
     */
    public function protect(RequestHandler|Closure $handler, ?string $loginPath = null): RequestHandler
    {
        $inner = $handler instanceof RequestHandler ? $handler : new ClosureRequestHandler($handler);

        return new ClosureRequestHandler(fn(Request $request): Response => $this->refusal($request, $loginPath) ?? $inner->handleRequest($request));
    }

    /**
     * The same check as {@see self::protect()}, as a middleware: for {@see \Raphp\Http\HttpServer::addMiddleware()},
     * which guards every route, or for a group of handlers.
     */
    public function guard(?string $loginPath = null): Middleware
    {
        $refusal = $this->refusal(...);

        return new class ($refusal, $loginPath) implements Middleware {
            /** @param Closure(Request, ?string): ?Response $refusal */
            public function __construct(private readonly Closure $refusal, private readonly ?string $loginPath) {}

            public function handleRequest(Request $request, RequestHandler $requestHandler): Response
            {
                return ($this->refusal)($request, $this->loginPath) ?? $requestHandler->handleRequest($request);
            }
        };
    }

    /**
     * Where to go after logging in: `$next` when it is a path on this site (`/account?tab=2`), `$default` otherwise.
     * Use it on the `next` value of the login form, so the form cannot send visitors to another site.
     */
    public static function localPath(?string $next, string $default = '/'): string
    {
        if ($next === null || !str_starts_with($next, '/') || str_starts_with($next, '//') || str_starts_with($next, '/\\')
            || preg_match('/[\x00-\x1f\x7f]/', $next) === 1) {
            return $default;
        }

        return $next;
    }

    private function find(Request $request): ?Authenticatable
    {
        $token = self::bearerToken($request);
        if ($token !== null) {
            return $this->users instanceof TokenUserProvider ? $this->users->findByTokenHash(ApiTokens::hash($token)) : null;
        }
        if (!$request->hasAttribute(Session::class)) {
            return null;
        }
        $id = Session::of($request)->get(self::SESSION_KEY);

        return is_string($id) ? $this->users->findById($id) : null;
    }

    private function refusal(Request $request, ?string $loginPath): ?Response
    {
        if ($this->user($request) !== null) {
            return null;
        }
        if ($loginPath !== null && in_array($request->getMethod(), ['GET', 'HEAD'], true) && self::bearerToken($request) === null) {
            $uri = $request->getUri();
            $next = $uri->getPath() . ($uri->getQuery() === '' ? '' : '?' . $uri->getQuery());

            return new Response(HttpStatus::SEE_OTHER, [
                'location' => $loginPath . (str_contains($loginPath, '?') ? '&' : '?') . 'next=' . rawurlencode($next),
                'cache-control' => 'no-store',
            ]);
        }
        $headers = ['content-type' => 'text/plain; charset=utf-8', 'cache-control' => 'no-store'];
        if ($this->users instanceof TokenUserProvider) {
            $headers['www-authenticate'] = 'Bearer';
        }

        return new Response(HttpStatus::UNAUTHORIZED, $headers, "Log in first.\n");
    }

    /** The token of an `Authorization: Bearer <token>` header, or null. */
    private static function bearerToken(Request $request): ?string
    {
        $header = $request->getHeader('authorization');
        if ($header === null || preg_match('/\ABearer +(\S+) *\z/i', $header, $match) !== 1) {
            return null;
        }

        return $match[1];
    }
}
