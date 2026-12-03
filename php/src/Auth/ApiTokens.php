<?php

declare(strict_types=1);

namespace Raphp\Auth;

use Raphp\Crypto\Crypto;

/**
 * API tokens for programs (plan P9.6): long random secrets sent as `Authorization: Bearer <token>`. Give the token to
 * its owner once and store only its hash; a stolen database then holds no usable token. The tokens are random enough
 * that a fast hash is safe for them, unlike passwords.
 *
 * ```php
 * $token = ApiTokens::create();             // show this once
 * $db->insert($userId, ApiTokens::hash($token));
 * ```
 */
final class ApiTokens
{
    /** The prefix of every token, which helps secret scanners find leaked ones. */
    public const string PREFIX = 'rpt_';

    private function __construct() {}

    /** A new token: the prefix and 43 URL-safe characters (32 random bytes). */
    public static function create(): string
    {
        return self::PREFIX . Crypto::randomToken(32);
    }

    /** The hash to store and to look the token up by: 64 hexadecimal digits. */
    public static function hash(string $token): string
    {
        return bin2hex(Crypto::hash('raphp.api-token' . "\0" . $token));
    }
}
