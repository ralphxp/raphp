<?php

declare(strict_types=1);

namespace Raphp\Tests\Auth;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Raphp\Auth\ApiTokens;
use Raphp\Auth\PasswordHasher;
use Raphp\Auth\SodiumPasswordHasher;
use Raphp\Auth\WorkerPasswordHasher;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Rpc\HandlerRegistry;
use Raphp\Rpc\RpcRequest;
use Raphp\Supervisor\Supervisor;

/** Argon2id hashes (plan P9.6), their RPC methods for a worker, and API tokens. */
final class PasswordHasherTest extends TestCase
{
    public function testHashAndVerify(): void
    {
        $hasher = self::fast();
        $hash = $hasher->hash('correct horse');

        self::assertStringStartsWith('$argon2id$v=19$m=8,t=1,p=1$', $hash);
        self::assertNotSame($hash, $hasher->hash('correct horse'), 'a fresh salt each time');
        self::assertTrue($hasher->verify($hash, 'correct horse'));
        self::assertFalse($hasher->verify($hash, 'correct horse '));
        self::assertFalse($hasher->verify('not a hash', 'correct horse'));
        self::assertFalse($hasher->verify('$argon2id$garbage', 'correct horse'));
        self::assertFalse($hasher->verify(password_hash('correct horse', PASSWORD_BCRYPT), 'correct horse'), 'only Argon2id');
        if (defined('PASSWORD_ARGON2I')) {
            self::assertFalse($hasher->verify(password_hash('correct horse', PASSWORD_ARGON2I), 'correct horse'), 'not Argon2i either, which libsodium would accept');
        }
        self::assertFalse($hasher->verify($hash, str_repeat('x', PasswordHasher::MAX_BYTES + 1)));
    }

    public function testNeedsRehash(): void
    {
        $weak = self::fast()->hash('pw');

        self::assertFalse(self::fast()->needsRehash($weak));
        self::assertTrue((new SodiumPasswordHasher(2, 16384))->needsRehash($weak), 'stronger settings now');
        self::assertTrue(self::fast()->needsRehash('not a hash'));
    }

    public function testPasswordLengthAndSettingsAreChecked(): void
    {
        $hasher = self::fast();
        self::assertTrue($hasher->verify($hasher->hash(str_repeat('x', PasswordHasher::MAX_BYTES)), str_repeat('x', PasswordHasher::MAX_BYTES)));
        foreach (['', str_repeat('x', PasswordHasher::MAX_BYTES + 1)] as $bad) {
            try {
                $hasher->hash($bad);
                self::fail('hashed a password of ' . strlen($bad) . ' bytes');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('a password is 1 to 4096 bytes long', $exception->getMessage());
            }
        }
        new SodiumPasswordHasher(SodiumPasswordHasher::MIN_OPS, SodiumPasswordHasher::MIN_MEMORY);
        foreach ([[0, 8192], [1, 8191]] as [$ops, $memory]) {
            try {
                new SodiumPasswordHasher($ops, $memory);
                self::fail("accepted {$ops} and {$memory}");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Argon2id needs at least 1 pass and 8192 bytes of memory', $exception->getMessage());
            }
        }
    }

    public function testTheWorkerMethods(): void
    {
        $handlers = new HandlerRegistry();
        self::fast()->register($handlers);

        $hash = $handlers->handle(new RpcRequest(SodiumPasswordHasher::METHOD_HASH, ['password' => 'pw']))->result;
        self::assertIsString($hash);
        self::assertTrue($handlers->handle(new RpcRequest(SodiumPasswordHasher::METHOD_VERIFY, ['hash' => $hash, 'password' => 'pw']))->result);
        self::assertFalse($handlers->handle(new RpcRequest(SodiumPasswordHasher::METHOD_VERIFY, ['hash' => $hash, 'password' => 'px']))->result);
        self::assertFalse($handlers->handle(new RpcRequest(SodiumPasswordHasher::METHOD_NEEDS_REHASH, ['hash' => $hash]))->result);
        $this->expectExceptionObject(new InvalidArgumentException('the parameter "password" is text'));
        $handlers->handle(new RpcRequest(SodiumPasswordHasher::METHOD_VERIFY, ['hash' => $hash, 'password' => 7]));
    }

    public function testTheWorkerHasherRefusesATooLongPasswordWithoutCallingTheWorker(): void
    {
        // A supervisor with no worker at all: any call would fail.
        $hasher = new WorkerPasswordHasher(new Supervisor(new ProcessSpawner(new ChannelFactory(), new NullLogger()), new NullLogger()), 'none');

        self::assertFalse($hasher->verify('$argon2id$v=19$m=8,t=1,p=1$x$y', str_repeat('x', PasswordHasher::MAX_BYTES + 1)));
    }

    public function testApiTokens(): void
    {
        $token = ApiTokens::create();

        self::assertMatchesRegularExpression('/\Arpt_[A-Za-z0-9_-]{43}\z/', $token);
        self::assertNotSame($token, ApiTokens::create());
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', ApiTokens::hash($token));
        self::assertSame(ApiTokens::hash($token), ApiTokens::hash($token));
        self::assertNotSame(ApiTokens::hash($token), ApiTokens::hash($token . 'x'));
        self::assertNotSame(bin2hex(sodium_crypto_generichash($token)), ApiTokens::hash($token), 'bound to its purpose');
    }

    private static function fast(): SodiumPasswordHasher
    {
        return new SodiumPasswordHasher(1, 8192);
    }
}
