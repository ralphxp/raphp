<?php

declare(strict_types=1);

namespace Raphp\Stream;

/**
 * Bytes that arrive in chunks: `read()` waits for the next chunk and returns null at the end. Iterating a stream
 * gives its chunks.
 *
 * While Raphp still uses Amp packages, this extends Amp's interface, so a Raphp stream can be given to them
 * (plan P10.3; the bridge goes in P10.12). Its `read()` takes any cancellation, Raphp's or Amp's.
 */
interface ReadableStream extends \Amp\ByteStream\ReadableStream {}
