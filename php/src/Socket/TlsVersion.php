<?php

declare(strict_types=1);

namespace Raphp\Socket;

/** The oldest TLS version a side accepts. 1.2 by default: older versions are broken. */
enum TlsVersion: string
{
    case V1_2 = '1.2';
    case V1_3 = '1.3';

    /** The crypto methods for PHP's streams: this version and every newer one. */
    public function methods(bool $server): int
    {
        $v13 = $server ? STREAM_CRYPTO_METHOD_TLSv1_3_SERVER : STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

        return $this === self::V1_3 ? $v13 : $v13 | ($server ? STREAM_CRYPTO_METHOD_TLSv1_2_SERVER : STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT);
    }
}
