<?php

declare(strict_types=1);

namespace Raphp\Crypto;

use InvalidArgumentException;
use SodiumException;

/**
 * Small cryptographic helpers over ext-sodium (plan P8.1), each with one safe choice made, so a caller cannot pick a
 * weak one:
 *
 * - random bytes and URL-safe tokens (the system's CSPRNG);
 * - hashing with BLAKE2b, and a keyed hash (a MAC) checked in constant time;
 * - sealing: authenticated encryption with XChaCha20-Poly1305 and a random nonce, bound to a context string, so data
 *   sealed for one purpose cannot be passed off as another's;
 * - deriving separate keys for separate purposes from one key.
 *
 * Every key is {@see self::KEY_BYTES} bytes, from {@see self::newKey()} or {@see self::deriveKey()}. Passwords are not
 * keys: hash them with PHP's `password_hash()` (Argon2id where available), which is built for them.
 */
final class Crypto
{
    public const int KEY_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES;   // 32

    /** The first byte of what {@see self::seal()} gives: the format, so a later one can be told apart. */
    private const string SEALED_V1 = "\x01";

    private const int NONCE_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;   // 24

    private const int TAG_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;   // 16

    private function __construct() {}

    /**
     * @param int $length at least 1
     *
     * @throws InvalidArgumentException when the length is below 1
     */
    public static function randomBytes(int $length): string
    {
        if ($length < 1) {
            throw new InvalidArgumentException("a random length is at least 1 byte, not {$length}");
        }

        return random_bytes($length);
    }

    /**
     * A random token for a URL, a cookie or a file name: `$bytes` random bytes in URL-safe base64 without padding
     * (`A-Z a-z 0-9 - _`); 32 bytes give 43 characters.
     *
     * @param int $bytes at least 16 (128 bits), so a token cannot be guessed
     *
     * @throws InvalidArgumentException when fewer than 16 bytes are asked for
     */
    public static function randomToken(int $bytes = 32): string
    {
        if ($bytes < 16) {
            throw new InvalidArgumentException("a token has at least 16 random bytes, not {$bytes}");
        }

        return sodium_bin2base64(random_bytes($bytes), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    /** A new random key for {@see self::seal()}, {@see self::mac()} and {@see self::deriveKey()}. */
    public static function newKey(): string
    {
        return random_bytes(self::KEY_BYTES);
    }

    /**
     * BLAKE2b of `$data`, as raw bytes (`bin2hex()` for text): fast, and as strong as SHA-3. Not for passwords.
     *
     * @param int $length the digest's length in bytes, 16 to 64
     *
     * @throws InvalidArgumentException when the length is outside 16 to 64
     */
    public static function hash(string $data, int $length = 32): string
    {
        if ($length < SODIUM_CRYPTO_GENERICHASH_BYTES_MIN || $length > SODIUM_CRYPTO_GENERICHASH_BYTES_MAX) {
            throw new InvalidArgumentException("a hash is 16 to 64 bytes long, not {$length}");
        }

        return sodium_crypto_generichash($data, '', $length);
    }

    /**
     * A message authentication code: keyed BLAKE2b, 32 bytes. Check one with {@see self::verifyMac()}, never with `===`.
     *
     * @throws InvalidArgumentException when the key is not {@see self::KEY_BYTES} bytes
     */
    public static function mac(string $key, string $data): string
    {
        self::checkKey($key);

        return sodium_crypto_generichash($data, $key, 32);
    }

    /**
     * Whether `$mac` is the code of `$data` under `$key`, compared in constant time.
     *
     * @throws InvalidArgumentException when the key is not {@see self::KEY_BYTES} bytes
     */
    public static function verifyMac(string $key, string $data, string $mac): bool
    {
        return hash_equals(self::mac($key, $data), $mac);
    }

    /** Whether two secrets are equal, compared in constant time: `$known` is yours, `$given` the one to check. */
    public static function equals(string $known, string $given): bool
    {
        return hash_equals($known, $given);
    }

    /**
     * Encrypts and authenticates `$plaintext`: whoever has the key can open it, nobody else can read it, and any change
     * is found. A new random nonce each time, so sealing the same data twice gives different results. Adds 41 bytes.
     *
     * @param string $context what the data is for (`"session"`, `"invite:v2"`): opening needs the same context, so data
     *                        sealed for one use cannot be passed off as another's. Not secret, not stored.
     *
     * @throws InvalidArgumentException when the key is not {@see self::KEY_BYTES} bytes
     */
    public static function seal(string $key, string $plaintext, string $context = ''): string
    {
        self::checkKey($key);
        $nonce = random_bytes(self::NONCE_BYTES);

        return self::SEALED_V1 . $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, self::SEALED_V1 . $context, $nonce, $key);
    }

    /**
     * Opens what {@see self::seal()} gave, with the same key and context.
     *
     * @throws CryptoException when it cannot be opened: altered, cut, another key or context, or not sealed data
     * @throws InvalidArgumentException when the key is not {@see self::KEY_BYTES} bytes
     */
    public static function open(string $key, string $sealed, string $context = ''): string
    {
        self::checkKey($key);
        if (strlen($sealed) < 1 + self::NONCE_BYTES + self::TAG_BYTES || $sealed[0] !== self::SEALED_V1) {
            throw new CryptoException('the sealed data cannot be opened');
        }
        try {
            $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($sealed, 1 + self::NONCE_BYTES), self::SEALED_V1 . $context, substr($sealed, 1, self::NONCE_BYTES), $key);
        } catch (SodiumException) {
            $plaintext = false;
        }
        if ($plaintext === false) {
            throw new CryptoException('the sealed data cannot be opened');
        }

        return $plaintext;
    }

    /**
     * A key for one purpose, derived from `$key`: the same inputs always give the same key, different purposes give
     * unrelated keys, and none of them tells anything about `$key`. One key in the configuration, separate keys for
     * sessions, invitations and the rest.
     *
     * @throws InvalidArgumentException when the key is not {@see self::KEY_BYTES} bytes, or the purpose is empty
     */
    public static function deriveKey(string $key, string $purpose): string
    {
        self::checkKey($key);
        if ($purpose === '') {
            throw new InvalidArgumentException('a derived key needs a purpose');
        }

        return sodium_crypto_generichash('raphp.derive-key.v1:' . $purpose, $key, self::KEY_BYTES);
    }

    /** @throws InvalidArgumentException */
    private static function checkKey(string $key): void
    {
        if (strlen($key) !== self::KEY_BYTES) {
            throw new InvalidArgumentException('a key is ' . self::KEY_BYTES . ' bytes (Crypto::newKey()), not ' . strlen($key));
        }
    }
}
