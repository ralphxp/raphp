<?php

declare(strict_types=1);

namespace Raphp\Stream;

/**
 * Reads the stream to its end and returns all of it.
 *
 * @throws BufferException when it is longer than `$limit` bytes
 * @throws \Amp\ByteStream\StreamException when the stream fails
 */
function buffer(\Amp\ByteStream\ReadableStream $source, ?\Raphp\Async\Cancellation $cancellation = null, int $limit = PHP_INT_MAX): string
{
    $chunks = [];
    $length = 0;
    while (($chunk = $source->read($cancellation)) !== null) {
        $chunks[] = $chunk;
        $length += strlen($chunk);
        if ($length > $limit) {
            throw new BufferException(implode('', $chunks), "the stream is longer than its limit of {$limit} bytes");
        }
    }

    return implode('', $chunks);
}

/**
 * Copies the source into the destination until the source ends; returns the number of bytes copied. The destination
 * is left open.
 *
 * @throws \Amp\ByteStream\StreamException when either stream fails
 */
function pipe(\Amp\ByteStream\ReadableStream $source, \Amp\ByteStream\WritableStream $destination, ?\Raphp\Async\Cancellation $cancellation = null): int
{
    $copied = 0;
    while (($chunk = $source->read($cancellation)) !== null) {
        $copied += strlen($chunk);
        $destination->write($chunk);
    }

    return $copied;
}

/**
 * The stream's lines, without their "\n" or "\r\n", however its chunks cut them. A last line without an ending is
 * given too; an empty stream gives none.
 *
 * @return \Generator<int, string, void, void>
 */
function splitLines(\Amp\ByteStream\ReadableStream $source, ?\Raphp\Async\Cancellation $cancellation = null): \Generator
{
    $rest = '';
    while (($chunk = $source->read($cancellation)) !== null) {
        $lines = explode("\n", $rest . $chunk);
        $rest = array_pop($lines);
        foreach ($lines as $line) {
            yield rtrim($line, "\r");
        }
    }
    if ($rest !== '') {
        yield rtrim($rest, "\r");
    }
}
