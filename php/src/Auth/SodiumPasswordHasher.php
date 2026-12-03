<?php

declare(strict_types=1);

namespace Raphp\Auth;

use InvalidArgumentException;
use Raphp\Rpc\HandlerRegistry;
use Raphp\Rpc\RpcRequest;

/**
 * Argon2id password hashes from ext-sodium (plan P9.6). Each hash or check takes a set amount of time and memory on
 * purpose (about 0.2 s and 64 MiB with the default settings), so it blocks: use it in a worker process, through
 * {@see self::register()} and {@see WorkerPasswordHasher}, never in a request handler.
 *
 * ```php
 * // in the worker's entry script
 * (new SodiumPasswordHasher())->register($handlers);
 * ```
 */
final readonly class SodiumPasswordHasher implements PasswordHasher
{
    /** The RPC method names {@see self::register()} uses, which {@see WorkerPasswordHasher} calls. */
    public const string METHOD_HASH = 'raphp.password.hash';

    public const string METHOD_VERIFY = 'raphp.password.verify';

    public const string METHOD_NEEDS_REHASH = 'raphp.password.needsRehash';

    /** libsodium's lowest settings for Argon2id: 1 pass, 8 KiB. */
    public const int MIN_OPS = 1;

    public const int MIN_MEMORY = 8192;

    /**
     * @param int $opsLimit passes over the memory; at least {@see self::MIN_OPS}
     * @param int $memLimit bytes of memory per hash; at least {@see self::MIN_MEMORY}
     *
     * @throws InvalidArgumentException when a limit is below libsodium's minimum
     */
    public function __construct(
        private int $opsLimit = SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
        private int $memLimit = SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
    ) {
        if ($opsLimit < self::MIN_OPS || $memLimit < self::MIN_MEMORY) {
            throw new InvalidArgumentException('Argon2id needs at least ' . self::MIN_OPS . ' pass and ' . self::MIN_MEMORY . ' bytes of memory');
        }
    }

    public function hash(string $password): string
    {
        if ($password === '' || strlen($password) > self::MAX_BYTES) {
            throw new InvalidArgumentException('a password is 1 to ' . self::MAX_BYTES . ' bytes long');
        }

        return sodium_crypto_pwhash_str($password, $this->opsLimit, $this->memLimit);
    }

    public function verify(string $hash, string $password): bool
    {
        if (strlen($password) > self::MAX_BYTES || !str_starts_with($hash, '$argon2id$')) {
            return false;
        }
        try {
            return sodium_crypto_pwhash_str_verify($hash, $password);
        } catch (\SodiumException) {
            return false;
        }
    }

    public function needsRehash(string $hash): bool
    {
        try {
            return sodium_crypto_pwhash_str_needs_rehash($hash, $this->opsLimit, $this->memLimit);
        } catch (\SodiumException) {
            return true;
        }
    }

    /** Answers {@see WorkerPasswordHasher}'s calls: call it in the entry script of the worker that hashes passwords. */
    public function register(HandlerRegistry $handlers): void
    {
        $text = static function (RpcRequest $request, string $key): string {
            $value = $request->params[$key] ?? null;
            if (!is_string($value)) {
                throw new InvalidArgumentException("the parameter \"{$key}\" is text");
            }

            return $value;
        };
        $handlers->register(self::METHOD_HASH, fn(RpcRequest $request): string => $this->hash($text($request, 'password')));
        $handlers->register(self::METHOD_VERIFY, fn(RpcRequest $request): bool => $this->verify($text($request, 'hash'), $text($request, 'password')));
        $handlers->register(self::METHOD_NEEDS_REHASH, fn(RpcRequest $request): bool => $this->needsRehash($text($request, 'hash')));
    }
}
