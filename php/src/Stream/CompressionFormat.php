<?php

declare(strict_types=1);

namespace Raphp\Stream;

/** The framing around deflate data: gzip (files, HTTP `gzip`), zlib (HTTP `deflate`), or none (inside other formats). */
enum CompressionFormat
{
    case Gzip;
    case Zlib;
    case Raw;

    /** The zlib extension's encoding constant. */
    public function encoding(): int
    {
        return match ($this) {
            self::Gzip => ZLIB_ENCODING_GZIP,
            self::Zlib => ZLIB_ENCODING_DEFLATE,
            self::Raw => ZLIB_ENCODING_RAW,
        };
    }
}
