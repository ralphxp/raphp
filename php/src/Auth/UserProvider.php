<?php

declare(strict_types=1);

namespace Raphp\Auth;

/**
 * Where users come from (plan P9.6): your database, a file, a directory service. The application owns its users;
 * {@see Authenticator} only asks for them. Both methods may wait on I/O.
 */
interface UserProvider
{
    /** The user with this {@see Authenticatable::authId()}, or null when there is none any more. */
    public function findById(string $id): ?Authenticatable;

    /** The user who logs in with this name or e-mail address, as typed in the login form; null when there is none. */
    public function findByLogin(string $login): ?Authenticatable;
}
