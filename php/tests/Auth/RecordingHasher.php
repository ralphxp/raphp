<?php

declare(strict_types=1);

namespace Raphp\Tests\Auth;

use Raphp\Auth\PasswordHasher;

/** A hasher that records each call: `plain:<password>` hashes, no work. */
final class RecordingHasher implements PasswordHasher
{
    /** @var list<array{string, string}> */
    public array $calls = [];

    public function hash(string $password): string
    {
        $this->calls[] = ['hash', $password];

        return "plain:{$password}";
    }

    public function verify(string $hash, string $password): bool
    {
        $this->calls[] = ['verify', $hash];

        return $hash === "plain:{$password}";
    }

    public function needsRehash(string $hash): bool
    {
        return false;
    }
}
