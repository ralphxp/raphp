<?php

declare(strict_types=1);

namespace Raphp\Http;

use Amp\Http\Server\Session\Base64UrlSessionIdGenerator;
use Amp\Http\Server\Session\SessionFactory;
use Amp\Http\Server\Session\SessionStorage;
use Amp\Sync\LocalKeyedMutex;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Raphp\Core\Clock\SystemClock;
use Raphp\Http\Server\Middleware;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;

/**
 * Sessions for an HTTP server (plan P9.2): a middleware that gives each request its browser's {@see Session}, by a
 * random id in a cookie, and saves it when the handler is done. Built on amphp/http-server-session (its locking, ids
 * and storage interface) with Raphp's limits:
 *
 * - a session ends after `$idleTimeout` seconds unused and `$maxAge` seconds after it began, whatever the storage;
 * - an id the browser sends that is unknown or ended is never taken up: a new session gets a new id;
 * - a session is at most `$maxBytes` (serialized); setting more throws {@see SessionException};
 * - the cookie has the {@see Cookies} defaults (`HttpOnly`, `SameSite=Lax`, `Secure` over TLS) and ends with the
 *   browser session; responses that use a session are `Cache-Control: private`.
 *
 * ```php
 * $server->addMiddleware(new Sessions());
 * $server->route('GET', '/', function (Request $request): Response {
 *     $session = Session::of($request);
 *     $session->set('visits', $session->get('visits', 0) + 1);
 *     ...
 * });
 * ```
 *
 * By default the sessions live in the master's memory ({@see MemorySessionStorage}, at most 10,000).
 */
final readonly class Sessions implements Middleware
{
    /** Seconds a session lives unused, by default: 30 minutes. */
    public const int IDLE_TIMEOUT = 1800;

    /** Seconds a session lives at most, by default: 8 hours. */
    public const int MAX_AGE = 28_800;

    /** The largest session by default, in bytes (serialized). */
    public const int MAX_BYTES = 8192;

    private SessionFactory $factory;

    private Cookies $cookies;

    private ClockInterface $clock;

    /**
     * @param SessionStorage|null $storage where sessions are kept; null for {@see MemorySessionStorage} in this process
     * @param Cookies|null $cookies the cookie's attributes (`secure:`, `sameSite:`, `path:`, `domain:`); its keys are
     *                              not used
     *
     * @throws InvalidArgumentException when a limit is not usable
     */
    public function __construct(
        ?SessionStorage $storage = null,
        private int $idleTimeout = self::IDLE_TIMEOUT,
        private int $maxAge = self::MAX_AGE,
        private int $maxBytes = self::MAX_BYTES,
        private string $cookieName = 'session',
        ?Cookies $cookies = null,
        ?ClockInterface $clock = null,
    ) {
        if ($idleTimeout < 1 || $maxAge < 1 || $maxBytes < 1) {
            throw new InvalidArgumentException('the idle timeout, the maximum age and the maximum size of a session are 1 or more');
        }
        $this->factory = new SessionFactory(
            new LocalKeyedMutex(),
            $storage ?? new MemorySessionStorage(lifetime: $idleTimeout, clock: $clock),
            new Base64UrlSessionIdGenerator(),
        );
        $this->cookies = $cookies ?? new Cookies();
        $this->clock = $clock ?? new SystemClock();
    }

    public function handleRequest(Request $request, RequestHandler $requestHandler): Response
    {
        $sent = $this->cookies->get($request, $this->cookieName);
        $session = new Session($this->factory->create($sent), $this->clock, $this->idleTimeout, $this->maxAge, $this->maxBytes);
        $request->setAttribute(Session::class, $session);
        try {
            $response = $requestHandler->handleRequest($request);
            if ($response->getStatus() >= 500) {
                $session->discard();
            } else {
                $session->save();
            }
        } finally {
            $session->discard();
        }

        $id = $session->id();
        if ($id !== null && $session->used()) {
            $this->cookies->set($request, $response, $this->cookieName, $id);
        } elseif ($id === null && $sent !== null) {
            $this->cookies->forget($request, $response, $this->cookieName);
        }
        if ($session->used()) {
            // a page made from one visitor's session is for that visitor only: no shared cache may keep it
            $kept = array_filter(
                array_map(trim(...), explode(',', (string) $response->getHeader('cache-control'))),
                static fn(string $token): bool => $token !== '' && !in_array(strtolower($token), ['public', 'private'], true),
            );
            $response->setHeader('cache-control', implode(', ', [...$kept, 'private']));
        }

        return $response;
    }
}
