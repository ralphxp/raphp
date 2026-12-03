# `Raphp\Crypto`

Generated from the code; do not edit by hand ([index](README.md)).

## Crypto

`final class Raphp\Crypto\Crypto`

Small cryptographic helpers over ext-sodium (plan P8.1), each with one safe choice made, so a caller cannot pick a
weak one:

- random bytes and URL-safe tokens (the system's CSPRNG);
- hashing with BLAKE2b, and a keyed hash (a MAC) checked in constant time;
- sealing: authenticated encryption with XChaCha20-Poly1305 and a random nonce, bound to a context string, so data
  sealed for one purpose cannot be passed off as another's;
- deriving separate keys for separate purposes from one key.

Every key is `self::KEY_BYTES` bytes, from `self::newKey()` or `self::deriveKey()`. Passwords are not
keys: hash them with PHP's `password_hash()` (Argon2id where available), which is built for them.

Constants:

- `KEY_BYTES = 32`

### Crypto::randomBytes()

```php
public static function randomBytes(int $length): string
```

- `@param` int $length at least 1
- `@throws` InvalidArgumentException when the length is below 1

### Crypto::randomToken()

```php
public static function randomToken(int $bytes = 32): string
```

A random token for a URL, a cookie or a file name: `$bytes` random bytes in URL-safe base64 without padding
(`A-Z a-z 0-9 - _`); 32 bytes give 43 characters.

- `@param` int $bytes at least 16 (128 bits), so a token cannot be guessed
- `@throws` InvalidArgumentException when fewer than 16 bytes are asked for

### Crypto::newKey()

```php
public static function newKey(): string
```

A new random key for `self::seal()`, `self::mac()` and `self::deriveKey()`.

### Crypto::hash()

```php
public static function hash(string $data, int $length = 32): string
```

BLAKE2b of `$data`, as raw bytes (`bin2hex()` for text): fast, and as strong as SHA-3. Not for passwords.

- `@param` int $length the digest's length in bytes, 16 to 64
- `@throws` InvalidArgumentException when the length is outside 16 to 64

### Crypto::mac()

```php
public static function mac(string $key, string $data): string
```

A message authentication code: keyed BLAKE2b, 32 bytes. Check one with `self::verifyMac()`, never with `===`.

- `@throws` InvalidArgumentException when the key is not `self::KEY_BYTES` bytes

### Crypto::verifyMac()

```php
public static function verifyMac(string $key, string $data, string $mac): bool
```

Whether `$mac` is the code of `$data` under `$key`, compared in constant time.

- `@throws` InvalidArgumentException when the key is not `self::KEY_BYTES` bytes

### Crypto::equals()

```php
public static function equals(string $known, string $given): bool
```

Whether two secrets are equal, compared in constant time: `$known` is yours, `$given` the one to check.

### Crypto::seal()

```php
public static function seal(string $key, string $plaintext, string $context = ''): string
```

Encrypts and authenticates `$plaintext`: whoever has the key can open it, nobody else can read it, and any change
is found. A new random nonce each time, so sealing the same data twice gives different results. Adds 41 bytes.

- `@param` string $context what the data is for (`"session"`, `"invite:v2"`): opening needs the same context, so data sealed for one use cannot be passed off as another's. Not secret, not stored.
- `@throws` InvalidArgumentException when the key is not `self::KEY_BYTES` bytes

### Crypto::open()

```php
public static function open(string $key, string $sealed, string $context = ''): string
```

Opens what `self::seal()` gave, with the same key and context.

- `@throws` CryptoException when it cannot be opened: altered, cut, another key or context, or not sealed data
- `@throws` InvalidArgumentException when the key is not `self::KEY_BYTES` bytes

### Crypto::deriveKey()

```php
public static function deriveKey(string $key, string $purpose): string
```

A key for one purpose, derived from `$key`: the same inputs always give the same key, different purposes give
unrelated keys, and none of them tells anything about `$key`. One key in the configuration, separate keys for
sessions, invitations and the rest.

- `@throws` InvalidArgumentException when the key is not `self::KEY_BYTES` bytes, or the purpose is empty

## CryptoException

`final class Raphp\Crypto\CryptoException` extends `Raphp\Error\RaphpException`

Sealed data that cannot be opened: altered, cut, sealed with another key or for another context, or not sealed by
`Crypto::seal()` at all. Deliberately says no more than that.
