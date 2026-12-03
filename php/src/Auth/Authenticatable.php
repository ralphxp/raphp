<?php

declare(strict_types=1);

namespace Raphp\Auth;

/**
 * A user that can log in (plan P9.6). Your own user class implements it; Raphp stores only {@see self::authId()} in the
 * session and never keeps the user object between requests.
 */
interface Authenticatable
{
    /** The id kept in the session and given back to {@see UserProvider::findById()}: stable, never reused. */
    public function authId(): string;

    /** The stored password hash ({@see PasswordHasher::hash()}), or null when this user cannot log in with a password. */
    public function passwordHash(): ?string;
}
