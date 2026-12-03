<?php

declare(strict_types=1);

namespace Raphp\Stream;

use Amp\ByteStream\ReadableStream;
use Amp\ByteStream\ReadableStreamIteratorAggregate;
use Amp\Cancellation;
use Closure;
use InflateContext;
use InvalidArgumentException;
use IteratorAggregate;

/**
 * Decompresses a stream as it is read (plan P8.1), over ext-zlib, safe for data from anyone:
 *
 * - **bounded memory**: the input goes to zlib in slices of 1 KiB, so one read gives at most about 1 MiB, however
 *   well the data compresses (deflate reaches about 1,000 to 1; Amp's own stream inflates a whole source chunk at once:
 *   65 KB became 64 MiB in one read, F88);
 * - **a limit on the total**: past `$maxBytes` of output the read fails, so a small "bomb" cannot fill the disk or
 *   memory of whatever consumes the stream;
 * - **only whole, single streams**: data cut short (no end marker), corrupt data, or anything after the end is an
 *   error, where Amp's stream returns what it got and reports a clean end (F88). Concatenated gzip members
 *   (`cat a.gz b.gz`) are taken as data after the end.
 *
 * Every failure is a {@see CompressionException} and closes the stream.
 *
 * @implements IteratorAggregate<int, string>
 */
final class DecompressingStream implements ReadableStream, IteratorAggregate
{
    use ReadableStreamIteratorAggregate;

    /** Input given to zlib at once: deflate's best ratio is about 1,032 to 1, so about 1 MiB out per slice at most. */
    private const int SLICE = 1024;

    private ?InflateContext $context;

    private string $input = '';

    private int $produced = 0;

    /** The input given to zlib so far, to compare with what it took. */
    private int $fed = 0;

    private bool $ended = false;

    /**
     * @param int $maxBytes the most output taken; at least 1
     *
     * @throws InvalidArgumentException when the limit is below 1
     */
    public function __construct(
        private readonly ReadableStream $source,
        private readonly int $maxBytes,
        CompressionFormat $format = CompressionFormat::Gzip,
    ) {
        if ($maxBytes < 1) {
            throw new InvalidArgumentException("a decompression limit is at least 1 byte, not {$maxBytes}");
        }
        $context = inflate_init($format->encoding());
        if ($context === false) {
            throw new InvalidArgumentException('zlib refused to start decompressing');   // not reached
        }
        $this->context = $context;
    }

    /** @throws CompressionException */
    public function read(?Cancellation $cancellation = null): ?string
    {
        while ($this->context !== null) {
            if ($this->input === '') {
                $chunk = $this->source->read($cancellation);
                if ($this->closedMeanwhile()) {
                    break;   // closed by another fiber while the source was read
                }
                if ($chunk === null) {
                    $this->context = null;
                    if (!$this->ended) {
                        $this->fail('the compressed data was cut short (it ends before its end marker)');
                    }

                    return null;
                }
                $this->input = $chunk;

                continue;
            }
            if ($this->ended) {
                $this->fail('there is more data after the end of the compressed stream');
            }

            $slice = substr($this->input, 0, self::SLICE);
            $this->input = substr($this->input, self::SLICE);
            $this->fed += strlen($slice);
            $output = @inflate_add($this->context, $slice, ZLIB_SYNC_FLUSH);
            if ($output === false) {
                $this->fail('the compressed data is corrupt');
            }
            if (inflate_get_status($this->context) === ZLIB_STREAM_END) {
                $this->ended = true;
                // What zlib did not take of the slice is data after the end.
                $left = $this->fed - inflate_get_read_len($this->context);
                $this->input = ($left > 0 ? substr($slice, -$left) : '') . $this->input;
            }
            $this->produced += strlen($output);
            if ($this->produced > $this->maxBytes) {
                $this->fail("the data is larger than {$this->maxBytes} bytes once decompressed");
            }
            if ($output !== '') {
                return $output;
            }
        }

        return null;
    }

    /** A method, not an inline check, because static analysis cannot see another fiber's close() during a read. */
    private function closedMeanwhile(): bool
    {
        return $this->context === null;
    }

    public function isReadable(): bool
    {
        return $this->context !== null;
    }

    public function close(): void
    {
        $this->context = null;
        $this->input = '';
        $this->source->close();
    }

    public function isClosed(): bool
    {
        return $this->source->isClosed();
    }

    public function onClose(Closure $onClose): void
    {
        $this->source->onClose($onClose);
    }

    /** @throws CompressionException */
    private function fail(string $why): never
    {
        $this->close();

        throw new CompressionException($why);
    }
}
