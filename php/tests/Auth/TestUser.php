<?php

declare(strict_types=1);

namespace Raphp\Tests\Auth;

use Raphp\Auth\Authenticatable;

/** A user of the authentication tests. */
final readonly class TestUser implements Authenticatable
{
    public function __construct(public string $id, public string $login, public ?string $hash, public ?string $tokenHash = null) {}

    public function authId(): string
    {
        return $this->id;
    }

    public function passwordHash(): ?string
    {
        return $this->hash;
    }
}
