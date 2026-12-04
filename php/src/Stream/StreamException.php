<?php

declare(strict_types=1);

namespace Raphp\Stream;

/**
 * A stream failed: the other side went away, or the bytes could not be read or written. Extends Amp's, so code that
 * catches Amp's catches it too, while Raphp still uses Amp packages (plan P10.3).
 */
class StreamException extends \Amp\ByteStream\StreamException {}
