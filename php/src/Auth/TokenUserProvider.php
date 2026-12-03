<?php

declare(strict_types=1);

namespace Raphp\Auth;

/**
 * A {@see UserProvider} that also knows API tokens (plan P9.6). Store only the hash of each token
 * ({@see ApiTokens::hash()}), never the token itself.
 */
interface TokenUserProvider extends UserProvider
{
    /** The user who owns the token with this hash (64 hexadecimal digits), or null when there is none or it was revoked. */
    public function findByTokenHash(string $hash): ?Authenticatable;
}
