<?php

declare(strict_types=1);

namespace Raphp\Tests\Stream;

use function Amp\ByteStream\buffer;

use Amp\ByteStream\ReadableBuffer;
use Amp\ByteStream\ReadableIterableStream;
use Amp\ByteStream\ReadableStream;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use Raphp\Stream\CompressingStream;
use Raphp\Stream\CompressionException;
use Raphp\Stream\CompressionFormat;
use Raphp\Stream\DecompressingStream;
use Raphp\Tests\Support\AsyncTestCase;

/**
 * Compression streams (plan P8.1): a 64 MiB round trip in bounded memory, a decompression bomb stopped at its limit
 * with each read bounded, and the inputs a decompressor must refuse (cut short, corrupt, more after the end).
 */
final class CompressionTest extends AsyncTestCase
{
    private const int MIB = 1024 * 1024;

    #[Group('slow')]
    public function testA64MibRoundTripInBoundedMemory(): void
    {
        $sent = hash_init('sha256');
        $source = new ReadableIterableStream((static function () use ($sent): \Generator {
            for ($i = 0; $i < 64 * 16; ++$i) {
                // 64 KiB: half random, half text: about 2 to 1, so zlib works for both kinds of data.
                $chunk = random_bytes(32 * 1024) . str_repeat("line {$i} of a log that repeats itself\n", 1000);
                $chunk = substr($chunk, 0, 64 * 1024);
                hash_update($sent, $chunk);
                yield $chunk;
            }
        })());

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $compressed = 0;
        $counted = new ReadableIterableStream((static function () use ($source, &$compressed): \Generator {
            foreach (new CompressingStream($source) as $chunk) {
                $compressed += strlen($chunk);
                yield $chunk;
            }
        })());
        $received = hash_init('sha256');
        $bytes = 0;
        foreach (new DecompressingStream($counted, 64 * self::MIB) as $chunk) {
            $bytes += strlen($chunk);
            hash_update($received, $chunk);
        }
        $growth = memory_get_peak_usage() - $before;

        self::assertSame(64 * self::MIB, $bytes);
        self::assertSame(hash_final($sent), hash_final($received));
        self::assertLessThan(48 * self::MIB, $compressed, 'it did compress');
        self::assertLessThan(4 * self::MIB, $growth, sprintf('peak growth %.1f MiB for 64 MiB through both', $growth / self::MIB));
    }

    public function testADecompressionBombStopsAtItsLimitWithEveryReadBounded(): void
    {
        $bomb = buffer(new CompressingStream(self::chunks(str_repeat("\0", self::MIB), 64), level: 9));
        self::assertLessThan(100 * 1024, strlen($bomb), '64 MiB of zeros, compressed');

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $stream = new DecompressingStream(new ReadableBuffer($bomb), 16 * self::MIB);
        $largest = 0;
        $total = 0;
        try {
            while (($chunk = $stream->read()) !== null) {
                $largest = max($largest, strlen($chunk));
                $total += strlen($chunk);
            }
            self::fail('the bomb went past its limit');
        } catch (CompressionException $refused) {
            self::assertSame('the data is larger than 16777216 bytes once decompressed', $refused->getMessage());
        }
        self::assertLessThanOrEqual(16 * self::MIB, $total, 'nothing past the limit was handed out');
        self::assertLessThanOrEqual(1100 * 1024, $largest, 'each read is about 1 MiB at most');
        self::assertLessThan(4 * self::MIB, memory_get_peak_usage() - $before);
        self::assertFalse($stream->isReadable());
        self::assertNull($stream->read(), 'a failed stream is closed');
    }

    public function testTheLimitIsExact(): void
    {
        $data = random_bytes(10_000);
        self::assertSame($data, buffer(new DecompressingStream(new ReadableBuffer((string) gzencode($data)), 10_000)));

        $this->expectException(CompressionException::class);
        buffer(new DecompressingStream(new ReadableBuffer((string) gzencode($data)), 9_999));
    }

    public function testEachFormatMatchesPhpsOwnFunctions(): void
    {
        $data = str_repeat('Raphp compresses ', 5000) . random_bytes(3000);
        $formats = [
            [CompressionFormat::Gzip, gzdecode(...), gzencode(...)],
            [CompressionFormat::Zlib, gzuncompress(...), gzcompress(...)],
            [CompressionFormat::Raw, gzinflate(...), gzdeflate(...)],
        ];
        foreach ($formats as [$format, $decode, $encode]) {
            $compressed = buffer(new CompressingStream(self::chunks($data, 1, 997), $format));
            self::assertSame($data, $decode($compressed), $format->name . ': ours read by PHP');
            self::assertSame($data, buffer(new DecompressingStream(self::chunks((string) $encode($data), 1, 1), strlen($data), $format)), $format->name . ': PHP read by ours, a byte at a time');
        }
        self::assertSame('', buffer(new DecompressingStream(new ReadableBuffer((string) gzencode('')), 1)), 'an empty stream');
        self::assertSame('', (string) gzdecode(buffer(new CompressingStream(new ReadableBuffer('')))));
    }

    public function testWhatADecompressorRefuses(): void
    {
        $gzip = (string) gzencode(str_repeat('abcdefgh', 20_000));
        $cases = [
            'the compressed data was cut short (it ends before its end marker)' => [substr($gzip, 0, intdiv(strlen($gzip), 2))],
            'the compressed data was cut short (it ends before its end marker) ' => [''],
            'there is more data after the end of the compressed stream' => [$gzip . 'x'],
            'there is more data after the end of the compressed stream ' => [$gzip, 'x'],
            'there is more data after the end of the compressed stream  ' => [$gzip . $gzip],
            'the compressed data is corrupt' => ["\x1f\x8b\x08\x00garbage-garbage-garbage"],
            'the compressed data is corrupt ' => [substr($gzip, 0, 20) . str_repeat("\xff", 100) . substr($gzip, 120)],
        ];
        foreach ($cases as $expected => $chunks) {
            $stream = new DecompressingStream(new ReadableIterableStream($chunks), 10 * self::MIB);
            try {
                while ($stream->read() !== null) {
                }
                self::fail("accepted: {$expected}");
            } catch (CompressionException $refused) {
                self::assertSame(trim($expected), $refused->getMessage());
                self::assertFalse($stream->isReadable());
            }
        }
    }

    public function testFlushingEachChunkMakesItReadableAtOnce(): void
    {
        $source = new ReadableIterableStream((static function (): \Generator {
            yield 'first message';
            yield 'second message';
        })());
        $compressing = new CompressingStream($source, flushEachChunk: true);
        $inflate = inflate_init(ZLIB_ENCODING_GZIP);
        self::assertNotFalse($inflate);

        self::assertSame('first message', inflate_add($inflate, (string) $compressing->read(), ZLIB_SYNC_FLUSH));
        self::assertSame('second message', inflate_add($inflate, (string) $compressing->read(), ZLIB_SYNC_FLUSH));

        $held = new CompressingStream(new ReadableIterableStream(['first message', 'second message']));
        $header = (string) $held->read();
        self::assertSame(10, strlen($header), 'without flushing, zlib emits only the gzip header first...');
        $rest = (string) $held->read();
        self::assertNull($held->read(), '...and the data at the end');
        self::assertSame('first messagesecond message', gzdecode($header . $rest));
    }

    public function testClosingAndChecks(): void
    {
        $source = new ReadableBuffer((string) gzencode(str_repeat('x', 100_000)));
        $stream = new DecompressingStream($source, self::MIB);
        self::assertTrue($stream->isReadable());
        $closed = false;
        $stream->onClose(static function () use (&$closed): void {
            $closed = true;
        });
        $stream->close();
        \Raphp\Async\delay(0);   // close callbacks run on the next tick
        self::assertTrue($stream->isClosed());
        self::assertTrue($source->isClosed());
        self::assertTrue($closed);
        self::assertNull($stream->read());

        $compressing = new CompressingStream(new ReadableBuffer('data'));
        $compressing->close();
        self::assertFalse($compressing->isReadable());
        self::assertNull($compressing->read());

        foreach ([static fn() => new CompressingStream(new ReadableBuffer(''), level: 10), static fn() => new CompressingStream(new ReadableBuffer(''), level: -2), static fn() => new DecompressingStream(new ReadableBuffer(''), 0)] as $make) {
            try {
                $make();
                self::fail('accepted a bad argument');
            } catch (InvalidArgumentException) {
            }
        }
    }

    /**
     * `$data` repeated `$times` times, in chunks of `$size` bytes (or whole).
     *
     * @param ?positive-int $size
     */
    private static function chunks(string $data, int $times, ?int $size = null): ReadableStream
    {
        return new ReadableIterableStream((static function () use ($data, $times, $size): \Generator {
            for ($i = 0; $i < $times; ++$i) {
                if ($size === null) {
                    yield $data;

                    continue;
                }
                foreach (str_split($data, $size) as $piece) {
                    yield $piece;
                }
            }
        })());
    }
}
