<?php

declare(strict_types=1);

namespace Raphp\Auth;

/** What {@see Authenticator::attempt()} found (plan P9.6). */
final readonly class LoginResult
{
    /**
     * @internal made by {@see Authenticator::attempt()}
     *
     * @param bool $succeeded true when the visitor is now logged in
     * @param Authenticatable|null $user the user who logged in; null when the attempt failed
     * @param int $retryAfter seconds before another attempt is allowed; above 0 only when the attempt was refused
     *                        without checking the password
     */
    public function __construct(public bool $succeeded, public ?Authenticatable $user = null, public int $retryAfter = 0) {}

    /** True when there were too many failures: answer 429 with a `Retry-After` header of {@see self::$retryAfter}. */
    public function throttled(): bool
    {
        return $this->retryAfter > 0;
    }
}
