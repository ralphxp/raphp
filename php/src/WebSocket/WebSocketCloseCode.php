<?php

declare(strict_types=1);

namespace Raphp\WebSocket;

/** The close codes of RFC 6455 section 7.4. */
final class WebSocketCloseCode
{
    public const int NORMAL_CLOSE = 1000;

    public const int GOING_AWAY = 1001;

    public const int PROTOCOL_ERROR = 1002;

    public const int UNACCEPTABLE_TYPE = 1003;

    /** Never sent: a close frame without a code. */
    public const int NONE = 1005;

    /** Never sent: the connection ended without a close frame. */
    public const int ABNORMAL_CLOSE = 1006;

    public const int INCONSISTENT_FRAME_DATA_TYPE = 1007;

    public const int POLICY_VIOLATION = 1008;

    public const int MESSAGE_TOO_LARGE = 1009;

    public const int EXPECTED_EXTENSION_MISSING = 1010;

    public const int UNEXPECTED_SERVER_ERROR = 1011;

    private function __construct() {}
}
