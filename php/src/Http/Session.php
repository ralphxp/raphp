<?php

declare(strict_types=1);

namespace Raphp\Http;

use Amp\Http\Server\Session\Session as AmpSession;
use LogicException;
use Psr\Clock\ClockInterface;
use Raphp\Http\Server\Request;

/**
 * One browser's session, for one request (plan P9.2). Get it in a handler with {@see self::of()}; the
 * {@see Sessions} middleware loads it and saves it.
 *
 * ```php
 * $session = Session::of($request);
 * $count = $session->get('count', 0) + 1;
 * $session->set('count', $count);
 * ```
 *
 * The first `get()` or `set()` of a request locks the session until the response is ready, so two requests of the
 * same browser take turns and neither loses the other's change. A request that never touches the session waits for
 * nothing. {@see self::save()} ends the turn early.
 *
 * Values may be anything PHP can serialize; keep them small (scalars and arrays). Nothing is saved when the handler
 * fails (a 5xx response).
 */
final class Session
{
    /** Where Raphp keeps the session's times, among the values. */
    private const string TIMES = "\0raphp";

    /** True once the session id the browser sent has been checked (or there was none). */
    private bool $checked = false;

    /** True when this request opened the session (read or changed it): the response gets the cookie. */
    private bool $used = false;

    /**
     * @internal made by {@see Sessions}
     */
    public function __construct(
        private readonly AmpSession $session,
        private readonly ClockInterface $clock,
        private readonly int $idleTimeout,
        private readonly int $maxAge,
        private readonly int $maxBytes,
    ) {}

    /**
     * The session of a request.
     *
     * @throws LogicException when the server has no {@see Sessions} middleware
     */
    public static function of(Request $request): self
    {
        $session = $request->hasAttribute(self::class) ? $request->getAttribute(self::class) : null;

        return $session instanceof self ? $session : throw new LogicException('no session: add the Sessions middleware (HttpServer::addMiddleware(new Sessions()))');
    }

    /** A value, or `$default` when the session has none under that key. */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->open(false) && $this->session->has($key) ? $this->session->get($key) : $default;
    }

    public function has(string $key): bool
    {
        return $this->open(false) && $this->session->has($key);
    }

    /** @return array<array-key, mixed> every value, by key (a key like "7" comes back as the integer 7, as in any PHP array) */
    public function all(): array
    {
        if (!$this->open(false)) {
            return [];
        }
        $data = $this->session->getData();
        // Raphp's own entries (the session's times, the CSRF token) start with "\0raphp"
        $data = array_filter($data, static fn(int|string $key): bool => !str_starts_with((string) $key, "\0raphp"), ARRAY_FILTER_USE_KEY);

        return $data;
    }

    /**
     * Sets a value. Starts a session (and its cookie) if the browser has none.
     *
     * @throws SessionException when the session would be larger than its limit
     */
    public function set(string $key, mixed $value): void
    {
        $this->open(true);
        $this->checkSize([...$this->session->getData(), $key => $value]);
        $this->session->set($key, $value);
    }

    public function remove(string $key): void
    {
        if ($this->open(false)) {
            $this->session->unset($key);
        }
    }

    /** Ends the session: its values are deleted and the browser's cookie with them (logging out). */
    public function clear(): void
    {
        if ($this->open(false)) {
            $this->session->destroy();
        }
    }

    /**
     * Gives the session a new id, keeping its values; the old id stops working at once. Call it when the visitor
     * logs in or gains rights, so an id someone else saw or planted is worth nothing.
     */
    public function regenerate(): void
    {
        $this->open(true);
        $this->session->regenerate();
    }

    /**
     * Saves now and lets other requests of this browser go on. A later `get()` or `set()` in this request locks the
     * session again and reads it afresh.
     *
     * @throws SessionException when the session is larger than its limit
     */
    public function save(): void
    {
        if (!$this->session->isLocked()) {
            return;
        }
        if (count($this->session->getData()) <= 1) {
            $this->session->destroy(); // only its times: nothing to keep

            return;
        }
        $this->checkSize($this->session->getData());
        $this->session->commit();
    }

    /** @internal for {@see Sessions}: true when this request read or changed the session */
    public function used(): bool
    {
        return $this->used;
    }

    /** @internal for {@see Sessions}: the id to put in the cookie, null when there is no session */
    public function id(): ?string
    {
        return $this->session->getId();
    }

    /** @internal for {@see Sessions}: after a failed handler, nothing is saved */
    public function discard(): void
    {
        $this->session->unlockAll();
    }

    /**
     * Locks and loads the session for this request. An id the browser sent that the store does not know, or whose
     * session has been idle or alive too long, is dropped: the session starts afresh with a new id when something is
     * set. Returns false when there is no session (nothing to read).
     */
    private function open(bool $create): bool
    {
        if ($this->session->isLocked()) {
            return true;
        }
        $now = $this->clock->now()->getTimestamp();
        if (!$this->checked && $this->session->getId() !== null) {
            $this->session->lock();
            $times = $this->session->get(self::TIMES);
            if (!is_array($times) || !is_int($times['created'] ?? null) || !is_int($times['seen'] ?? null)
                || $now - $times['seen'] >= $this->idleTimeout || $now - $times['created'] >= $this->maxAge) {
                $this->session->destroy(); // unknown (perhaps made up by the browser), idle or too old: unlocked, no id
            }
        }
        $this->checked = true;
        if (!$this->session->isLocked()) {
            if ($this->session->getId() === null && !$create) {
                return false;
            }
            $this->session->lock();
        }
        $this->used = true;
        $times = $this->session->get(self::TIMES);
        $this->session->set(self::TIMES, ['created' => is_array($times) && is_int($times['created'] ?? null) ? $times['created'] : $now, 'seen' => $now]);

        return true;
    }

    /** @param array<array-key, mixed> $data */
    private function checkSize(array $data): void
    {
        $bytes = strlen(serialize($data));
        if ($bytes > $this->maxBytes) {
            throw new SessionException("the session would be {$bytes} bytes, over its limit of {$this->maxBytes}: keep large data elsewhere and only its id in the session");
        }
    }
}
