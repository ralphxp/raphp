# Cryptography

`Raphp\Crypto\Crypto` has small static helpers over ext-sodium for random tokens, hashes, message authentication codes
and encryption. Each one makes the safe choice for you, so there are no algorithms or modes to pick.

## Random bytes and tokens

```php
<?php

declare(strict_types=1);

use Raphp\Crypto\Crypto;

require __DIR__ . '/../../vendor/autoload.php';

$bytes = Crypto::randomBytes(16);   // 16 raw random bytes
$token = Crypto::randomToken();     // 43 characters: A-Z a-z 0-9 - _
```

- `randomToken($bytes = 32)` gives URL-safe base64 without padding, ready for a URL, a cookie or a file name. It needs
  at least 16 random bytes (22 characters); fewer throws `InvalidArgumentException`.
- Both use the system's secure random source.

All methods are listed in the [`Crypto`](../api/Crypto.md#crypto) reference.

## Hashing

```php
echo bin2hex(Crypto::hash('hello')), "\n";   // 324dcf027dd4a30a932c441f365a25e86b173defa4b8e58948253471b81b72cf
```

`hash($data, $length = 32)` is BLAKE2b, returned as raw bytes; use `bin2hex()` for text. The length is 16 to 64 bytes.
It is fast and strong, and meant for data, checksums and cache keys.

> **Warning:** never hash passwords with `hash()`. Use PHP's `password_hash()` and `password_verify()`. They are slow
> on purpose and block the loop, so run them in a [worker](workers.md).

## Keys

Every key is 32 bytes (`Crypto::KEY_BYTES`):

```php
$key = Crypto::newKey();
```

Store it as you would any secret, for example base64-encoded in an environment variable. A key of the wrong length
throws `InvalidArgumentException` ("a key is 32 bytes (Crypto::newKey()), not 5").

### One key per purpose

Keep one master key, and derive a separate key for each use:

```php
$sessionKey = Crypto::deriveKey($key, 'session');
$inviteKey = Crypto::deriveKey($key, 'invite');
```

The same key and purpose always give the same derived key. Different purposes give unrelated keys, and a derived key
tells nothing about the master key.

## Message authentication codes

A MAC proves that data was made by someone who holds the key and was not changed:

```php
$mac = Crypto::mac($sessionKey, 'order 17');          // 32 raw bytes
Crypto::verifyMac($sessionKey, 'order 17', $mac);     // true
Crypto::verifyMac($sessionKey, 'order 18', $mac);     // false
```

Always check with `verifyMac()`, never with `===`: it compares in constant time, so the time it takes leaks nothing.
To compare two other secrets, such as an API token, use `Crypto::equals($known, $given)`.

## Sealing and opening

`seal()` encrypts and authenticates data: only someone with the key can read it, and any change is detected.

```php
use Raphp\Crypto\CryptoException;

$sealed = Crypto::seal($key, 'user=42', context: 'session');
echo Crypto::open($key, $sealed, context: 'session'), "\n";   // user=42

try {
    Crypto::open($key, $sealed, context: 'invite');
} catch (CryptoException $e) {
    echo $e->getMessage(), "\n";   // the sealed data cannot be opened
}
```

- The **context** says what the data is for (`session`, `invite:v2`). Opening needs the same context, so data sealed
  for one use cannot be passed off as another's. It is not secret and not stored in the output.
- Each seal uses a new random nonce, so sealing the same data twice gives different results.
- The output is raw bytes, 41 bytes longer than the input. For a cookie or URL, encode it, for example with
  `sodium_bin2base64($sealed, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING)`.
- `open()` throws `CryptoException` when the data was changed, cut, sealed with another key or context, or is not
  sealed data at all. The message does not say which, on purpose.

The algorithm is XChaCha20-Poly1305. Sealed data starts with a format byte, so a future format can be told apart.
