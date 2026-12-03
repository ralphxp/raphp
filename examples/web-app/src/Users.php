<?php

declare(strict_types=1);

namespace Raphp\Examples\WebApp;

use Raphp\Auth\Authenticatable;
use Raphp\Auth\TokenUserProvider;

/**
 * The site's users, kept in memory: a real application keeps them in a database. The site owns its users; Raphp's
 * `Authenticator` only asks for them through these methods.
 */
final class Users implements TokenUserProvider
{
    /** @var array<string, User> by id */
    private array $users = [];

    public function add(string $name, string $email, string $hash): User
    {
        $user = new User((string) (count($this->users) + 1), $name, $email, $hash);
        $this->users[$user->id] = $user;

        return $user;
    }

    public function findById(string $id): ?Authenticatable
    {
        return $this->users[$id] ?? null;
    }

    public function findByLogin(string $login): ?Authenticatable
    {
        foreach ($this->users as $user) {
            if (strcasecmp($user->email, trim($login)) === 0) {
                return $user;
            }
        }

        return null;
    }

    public function findByTokenHash(string $hash): ?Authenticatable
    {
        foreach ($this->users as $user) {
            foreach ($user->tokenHashes as $known) {
                if (hash_equals($known, $hash)) {
                    return $user;
                }
            }
        }

        return null;
    }
}
