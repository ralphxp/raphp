<?php

declare(strict_types=1);

namespace Raphp\Examples\WebApp;

use Raphp\Auth\Authenticatable;

/** A user of the site. */
final class User implements Authenticatable
{
    /** @var list<string> hashes of the user's API tokens */
    public array $tokenHashes = [];

    public function __construct(public readonly string $id, public readonly string $name, public readonly string $email, private readonly string $hash) {}

    public function authId(): string
    {
        return $this->id;
    }

    public function passwordHash(): string
    {
        return $this->hash;
    }
}
