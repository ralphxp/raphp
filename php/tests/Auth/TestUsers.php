<?php

declare(strict_types=1);

namespace Raphp\Tests\Auth;

use Raphp\Auth\Authenticatable;
use Raphp\Auth\TokenUserProvider;

/** Users in an array; it counts its lookups. */
final class TestUsers implements TokenUserProvider
{
    /** @var list<string> */
    public array $lookups = [];

    /** @param list<TestUser> $users */
    public function __construct(public array $users = []) {}

    public function findById(string $id): ?Authenticatable
    {
        $this->lookups[] = "id:{$id}";
        foreach ($this->users as $user) {
            if ($user->id === $id) {
                return $user;
            }
        }

        return null;
    }

    public function findByLogin(string $login): ?Authenticatable
    {
        $this->lookups[] = "login:{$login}";
        foreach ($this->users as $user) {
            if (strcasecmp($user->login, trim($login)) === 0) {
                return $user;
            }
        }

        return null;
    }

    public function findByTokenHash(string $hash): ?Authenticatable
    {
        $this->lookups[] = "token:{$hash}";
        foreach ($this->users as $user) {
            if ($user->tokenHash !== null && hash_equals($user->tokenHash, $hash)) {
                return $user;
            }
        }

        return null;
    }
}
