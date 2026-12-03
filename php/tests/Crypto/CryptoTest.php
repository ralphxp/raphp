<?php

declare(strict_types=1);

namespace Raphp\Tests\Crypto;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Raphp\Crypto\Crypto;
use Raphp\Crypto\CryptoException;

/** The crypto helpers (plan P8.1): known answers, round trips, and every way sealed data can be refused. */
final class CryptoTest extends TestCase
{
    public function testRandomBytesAndTokens(): void
    {
        self::assertSame(1, strlen(Crypto::randomBytes(1)));
        self::assertSame(64, strlen(Crypto::randomBytes(64)));
        self::assertNotSame(Crypto::randomBytes(16), Crypto::randomBytes(16));

        $token = Crypto::randomToken();
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $token, '32 bytes, URL-safe, no padding');
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{22}\z/', Crypto::randomToken(16));
        self::assertNotSame($token, Crypto::randomToken());

        foreach ([static fn() => Crypto::randomBytes(0), static fn() => Crypto::randomToken(15)] as $call) {
            try {
                $call();
                self::fail('accepted too little randomness');
            } catch (InvalidArgumentException) {
            }
        }
    }

    public function testHashingGivesBlake2b(): void
    {
        self::assertSame('bddd813c634239723171ef3fee98579b94964e3bb1cb3e427262c8c068d52319', bin2hex(Crypto::hash('abc')));
        self::assertSame('0e5751c026e543b2e8ab2eb06099daa1d1e5df47778f7787faab45cdf12fe3a8', bin2hex(Crypto::hash('')));
        self::assertSame(16, strlen(Crypto::hash('abc', 16)));
        self::assertSame(64, strlen(Crypto::hash('abc', 64)));
        foreach ([15, 65] as $length) {
            try {
                Crypto::hash('abc', $length);
                self::fail("accepted a {$length}-byte hash");
            } catch (InvalidArgumentException) {
            }
        }
    }

    public function testAMacIsKeyedAndCheckedInConstantTime(): void
    {
        $key = Crypto::newKey();
        self::assertSame(Crypto::KEY_BYTES, strlen($key));
        $mac = Crypto::mac($key, 'message');
        self::assertSame(32, strlen($mac));
        self::assertSame($mac, Crypto::mac($key, 'message'));
        self::assertNotSame($mac, Crypto::mac(Crypto::newKey(), 'message'));
        self::assertNotSame(Crypto::hash('message'), $mac);

        self::assertTrue(Crypto::verifyMac($key, 'message', $mac));
        self::assertFalse(Crypto::verifyMac($key, 'messagE', $mac));
        self::assertFalse(Crypto::verifyMac($key, 'message', substr($mac, 0, 31)));
        self::assertFalse(Crypto::verifyMac($key, 'message', $mac ^ str_repeat("\0", 31) . "\1"));
        self::assertTrue(Crypto::equals('secret', 'secret'));
        self::assertFalse(Crypto::equals('secret', 'secreT'));
    }

    public function testSealAndOpen(): void
    {
        $key = Crypto::newKey();
        foreach (['', 'hello', random_bytes(100_000)] as $plaintext) {
            $sealed = Crypto::seal($key, $plaintext, 'session');
            self::assertSame(strlen($plaintext) + 41, strlen($sealed));
            self::assertStringNotContainsString('hello', $sealed);
            self::assertSame($plaintext, Crypto::open($key, $sealed, 'session'));
        }
        self::assertNotSame(Crypto::seal($key, 'same'), Crypto::seal($key, 'same'), 'a new nonce each time');
        self::assertSame('no context', Crypto::open($key, Crypto::seal($key, 'no context')));
    }

    public function testSealedDataIsRefusedWhenAnythingDiffers(): void
    {
        $key = Crypto::newKey();
        $sealed = Crypto::seal($key, 'the payload', 'invite');
        $refused = [
            'another key' => [Crypto::newKey(), $sealed, 'invite'],
            'another context' => [$key, $sealed, 'session'],
            'no context' => [$key, $sealed, ''],
            'cut by a byte' => [$key, substr($sealed, 0, -1), 'invite'],
            'shorter than any sealed data' => [$key, substr($sealed, 0, 40), 'invite'],
            'empty' => [$key, '', 'invite'],
            'another version' => [$key, "\x02" . substr($sealed, 1), 'invite'],
            'a byte added' => [$key, $sealed . 'x', 'invite'],
        ];
        for ($i = 0; $i < strlen($sealed); ++$i) {
            $refused["byte {$i} flipped"] = [$key, substr_replace($sealed, chr(ord($sealed[$i]) ^ 0x01), $i, 1), 'invite'];
        }
        foreach ($refused as $case => [$withKey, $data, $context]) {
            try {
                Crypto::open($withKey, $data, $context);
                self::fail("opened: {$case}");
            } catch (CryptoException $error) {
                self::assertSame('the sealed data cannot be opened', $error->getMessage());
            }
        }
    }

    public function testDerivedKeys(): void
    {
        $key = Crypto::newKey();
        $sessions = Crypto::deriveKey($key, 'sessions');
        self::assertSame(Crypto::KEY_BYTES, strlen($sessions));
        self::assertSame($sessions, Crypto::deriveKey($key, 'sessions'), 'the same inputs, the same key');
        self::assertNotSame($sessions, Crypto::deriveKey($key, 'invites'));
        self::assertNotSame($sessions, Crypto::deriveKey(Crypto::newKey(), 'sessions'));
        self::assertNotSame($sessions, Crypto::mac($key, 'sessions'), 'not the MAC of the purpose');
        self::assertSame('x', Crypto::open($sessions, Crypto::seal($sessions, 'x')));

        $this->expectException(InvalidArgumentException::class);
        Crypto::deriveKey($key, '');
    }

    public function testKeysMustBeTheRightLength(): void
    {
        $calls = [
            'seal' => static fn(string $key) => Crypto::seal($key, 'x'),
            'open' => static fn(string $key) => Crypto::open($key, str_repeat("\x01", 64)),
            'mac' => static fn(string $key) => Crypto::mac($key, 'x'),
            'verifyMac' => static fn(string $key) => Crypto::verifyMac($key, 'x', 'y'),
            'deriveKey' => static fn(string $key) => Crypto::deriveKey($key, 'x'),
        ];
        foreach ($calls as $name => $call) {
            foreach ([31, 33, 0] as $length) {
                try {
                    $call(str_repeat('k', $length));
                    self::fail("{$name} took a {$length}-byte key");
                } catch (InvalidArgumentException $error) {
                    self::assertSame("a key is 32 bytes (Crypto::newKey()), not {$length}", $error->getMessage());
                }
            }
        }
    }
}
