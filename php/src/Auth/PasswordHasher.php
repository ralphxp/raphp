<?php

declare(strict_types=1);

namespace Raphp\Auth;

use InvalidArgumentException;

/**
 * Hashes and checks passwords (plan P9.6). {@see SodiumPasswordHasher} does the work and blocks while it does;
 * {@see WorkerPasswordHasher} sends it to a worker process, which is what a server uses.
 */
interface PasswordHasher
{
    /** The longest password accepted, in bytes. */
    public const int MAX_BYTES = 4096;

    /**
     * A new hash of the password, with a fresh salt, to store.
     *
     * @throws InvalidArgumentException when the password is empty or longer than {@see self::MAX_BYTES}
     */
    public function hash(string $password): string;

    /** True when the password matches the hash. False for any other hash, including one that is not a hash at all. */
    public function verify(string $hash, string $password): bool;

    /** True when the hash was made with weaker settings than the current ones: hash the password again and store it. */
    public function needsRehash(string $hash): bool;
}
