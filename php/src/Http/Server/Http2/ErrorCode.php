<?php

declare(strict_types=1);

namespace Raphp\Http\Server\Http2;

/**
 * HTTP/2 error codes (RFC 9113 7).
 *
 * @internal
 */
final class ErrorCode
{
    public const int NO_ERROR = 0x0;

    public const int PROTOCOL_ERROR = 0x1;

    public const int INTERNAL_ERROR = 0x2;

    public const int FLOW_CONTROL_ERROR = 0x3;

    public const int SETTINGS_TIMEOUT = 0x4;

    public const int STREAM_CLOSED = 0x5;

    public const int FRAME_SIZE_ERROR = 0x6;

    public const int REFUSED_STREAM = 0x7;

    public const int CANCEL = 0x8;

    public const int COMPRESSION_ERROR = 0x9;

    public const int CONNECT_ERROR = 0xa;

    public const int ENHANCE_YOUR_CALM = 0xb;

    public const int INADEQUATE_SECURITY = 0xc;

    public const int HTTP_1_1_REQUIRED = 0xd;

    private function __construct() {}
}
