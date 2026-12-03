<?php

declare(strict_types=1);

namespace Raphp\Auth;

use InvalidArgumentException;
use Raphp\Error\RpcException;
use Raphp\Supervisor\Supervisor;

/**
 * Hashes and checks passwords in a worker process (plan P9.6), so the server's event loop never waits on Argon2id.
 * The worker registers a {@see SodiumPasswordHasher} ({@see SodiumPasswordHasher::register()}); the settings live
 * there. A pool of workers checks that many passwords at once.
 *
 * ```php
 * $supervisor->register(new WorkerDefinition('passwords', (new SelfCommand())->resolve(__DIR__ . '/password-worker.php'), pool: 2));
 * $passwords = new WorkerPasswordHasher($supervisor, 'passwords');
 * ```
 */
final readonly class WorkerPasswordHasher implements PasswordHasher
{
    /** @param float $timeout seconds to wait for each answer once a worker has the call */
    public function __construct(private Supervisor $supervisor, private string $worker = 'passwords', private float $timeout = 10.0) {}

    /** @throws RpcException when the worker cannot answer */
    public function hash(string $password): string
    {
        if ($password === '' || strlen($password) > self::MAX_BYTES) {
            throw new InvalidArgumentException('a password is 1 to ' . self::MAX_BYTES . ' bytes long');
        }

        $hash = $this->call(SodiumPasswordHasher::METHOD_HASH, ['password' => $password]);

        return is_string($hash) ? $hash : throw new \UnexpectedValueException('the password worker answered without a hash');
    }

    /** @throws RpcException when the worker cannot answer */
    public function verify(string $hash, string $password): bool
    {
        if (strlen($password) > self::MAX_BYTES) {
            return false;
        }

        return $this->call(SodiumPasswordHasher::METHOD_VERIFY, ['hash' => $hash, 'password' => $password]) === true;
    }

    /** @throws RpcException when the worker cannot answer */
    public function needsRehash(string $hash): bool
    {
        return $this->call(SodiumPasswordHasher::METHOD_NEEDS_REHASH, ['hash' => $hash]) === true;
    }

    /** @param array<string, string> $params */
    private function call(string $method, array $params): mixed
    {
        return $this->supervisor->call($this->worker, $method, $params, $this->timeout);
    }
}
