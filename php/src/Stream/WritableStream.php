<?php

declare(strict_types=1);

namespace Raphp\Stream;

/**
 * Where bytes are written: `write()` returns once the bytes are handed on (it waits while the other side is slow),
 * `end()` writes nothing more and closes. Extends Amp's interface while Raphp still uses Amp packages (plan P10.3).
 */
interface WritableStream extends \Amp\ByteStream\WritableStream {}
