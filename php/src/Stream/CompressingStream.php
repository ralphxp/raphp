<?php

declare(strict_types=1);

namespace Raphp\Stream;

use Amp\ByteStream\ReadableStream;
use Amp\ByteStream\ReadableStreamIteratorAggregate;
use Amp\Cancellation;
use Closure;
use DeflateContext;
use InvalidArgumentException;
use IteratorAggregate;

/**
 * Compresses a stream as it is read (plan P8.1), over ext-zlib: memory stays at about one source chunk and zlib's own
 * state (about 256 KiB), whatever the length of the stream.
 *
 * ```php
 * pipe(new CompressingStream($file), $socket);   // gzip by default
 * ```
 *
 * By default zlib decides when to emit, which compresses best; with `$flushEachChunk` every source chunk is emitted
 * as soon as it is read (a live feed that the reader must see at once), at some cost in size.
 *
 * @implements IteratorAggregate<int, string>
 */
final class CompressingStream implements ReadableStream, IteratorAggregate
{
    use ReadableStreamIteratorAggregate;

    private ?DeflateContext $context;

    /**
     * @param int $level 0 (stored) to 9 (smallest); -1 is zlib's default, 6
     *
     * @throws InvalidArgumentException when the level is out of range
     */
    public function __construct(
        private readonly ReadableStream $source,
        CompressionFormat $format = CompressionFormat::Gzip,
        int $level = -1,
        private readonly bool $flushEachChunk = false,
    ) {
        if ($level < -1 || $level > 9) {
            throw new InvalidArgumentException("a compression level is -1 to 9, not {$level}");
        }
        $context = deflate_init($format->encoding(), ['level' => $level]);
        if ($context === false) {
            throw new InvalidArgumentException('zlib refused to start compressing');   // not reached with a valid level
        }
        $this->context = $context;
    }

    /** @throws CompressionException when zlib fails (not seen in practice) */
    public function read(?Cancellation $cancellation = null): ?string
    {
        while ($this->context !== null) {
            $chunk = $this->source->read($cancellation);
            if ($this->closedMeanwhile()) {
                break;   // closed by another fiber while the source was read
            }
            $finished = $chunk === null;
            $output = deflate_add($this->context, $chunk ?? '', match (true) {
                $finished => ZLIB_FINISH,
                $this->flushEachChunk => ZLIB_SYNC_FLUSH,
                default => ZLIB_NO_FLUSH,
            });
            if ($output === false) {
                $this->close();

                throw new CompressionException('zlib failed to compress');
            }
            if ($finished) {
                $this->context = null;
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
}
