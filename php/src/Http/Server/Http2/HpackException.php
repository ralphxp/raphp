<?php

declare(strict_types=1);

namespace Raphp\Http\Server\Http2;

/** A header block that cannot be decoded: a COMPRESSION_ERROR, which ends the connection (RFC 9113 4.3). */
final class HpackException extends \RuntimeException {}
