<?php

declare(strict_types=1);

namespace Raphp\Stream;

use Amp\ByteStream\StreamException;

/**
 * Compressed data that cannot be taken: corrupt, cut short, followed by more data, or larger once decompressed than
 * the limit allows. A `StreamException`, like any other failed read, so code that handles those handles this too.
 */
final class CompressionException extends StreamException {}
