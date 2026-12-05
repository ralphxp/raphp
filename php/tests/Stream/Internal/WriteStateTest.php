<?php

declare(strict_types=1);

namespace Raphp\Tests\Stream\Internal;

use PHPUnit\Framework\TestCase;
use Raphp\Stream\Internal\WriteState;
use Raphp\Tests\Support\WinsockLikeStream;

/**
 * Writes sliced as Windows needs them (F132): the same code run here against a stream that behaves as Winsock was
 * measured to, taking any write whole while its buffer is not full.
 */
final class WriteStateTest extends TestCase
{
    private bool $wasSliced;

    protected function setUp(): void
    {
        $this->wasSliced = WriteState::$sliced;
        if (!\in_array(WinsockLikeStream::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(WinsockLikeStream::SCHEME, WinsockLikeStream::class);
        }
        WinsockLikeStream::$taken = '';
        WinsockLikeStream::$calls = [];
        WinsockLikeStream::$script = [];
    }

    protected function tearDown(): void
    {
        WriteState::$sliced = $this->wasSliced;
    }

    /** @return resource */
    private static function stream()
    {
        $stream = fopen(WinsockLikeStream::SCHEME . '://buffer', 'w');
        self::assertIsResource($stream);
        stream_set_chunk_size($stream, 1 << 24); // PHP hands each write to the stream whole, as it does to a socket
        stream_set_write_buffer($stream, 0);

        return $stream;
    }

    public function testASlicedWriteStopsSoonAfterTheBufferIsFull(): void
    {
        WriteState::$sliced = true;
        $bytes = random_bytes(1 << 20);

        $written = (new WriteState(self::stream()))->writeNow($bytes);

        self::assertIsInt($written);
        self::assertLessThanOrEqual(WinsockLikeStream::BUFFER + WriteState::SLICE, $written, 'about a slice beyond the buffer, not the whole write');
        self::assertGreaterThanOrEqual(WinsockLikeStream::BUFFER, $written);
        self::assertSame(substr($bytes, 0, $written), WinsockLikeStream::$taken, 'the bytes taken are the first ones, in order');
        self::assertLessThanOrEqual(WriteState::SLICE, max([0, ...WinsockLikeStream::$calls]), 'no call hands over more than a slice');
    }

    public function testUnslicedTheSameStreamTakesTheWholeWrite(): void
    {
        WriteState::$sliced = false; // the contrast: what Windows did before F132

        $written = (new WriteState(self::stream()))->writeNow(str_repeat('x', 1 << 20));

        self::assertSame(1 << 20, $written);
    }

    public function testAWriteNoLargerThanASliceIsOneCall(): void
    {
        WriteState::$sliced = true;

        self::assertSame(WriteState::SLICE, (new WriteState(self::stream()))->writeNow(str_repeat('y', WriteState::SLICE)));
        self::assertSame([WriteState::SLICE], WinsockLikeStream::$calls);
    }

    public function testASliceTakenInPartStopsTheWriteEvenIfMoreWouldBeTaken(): void
    {
        WriteState::$sliced = true;
        // PHP itself offers the rest of a short write once more (refused here); a fourth call would take a whole slice.
        WinsockLikeStream::$script = [WriteState::SLICE, 100, 0, WriteState::SLICE];

        self::assertSame(WriteState::SLICE + 100, (new WriteState(self::stream()))->writeNow(str_repeat('p', 4 * WriteState::SLICE)));
        self::assertSame([WriteState::SLICE, WriteState::SLICE, WriteState::SLICE - 100], WinsockLikeStream::$calls, 'nothing after the short slice');
    }

    public function testAWriteTakenWholeEndsWithItsLastSlice(): void
    {
        WriteState::$sliced = true;
        WinsockLikeStream::$script = [WriteState::SLICE, WriteState::SLICE, WriteState::SLICE];

        self::assertSame(2 * WriteState::SLICE, (new WriteState(self::stream()))->writeNow(str_repeat('q', 2 * WriteState::SLICE)));
        self::assertSame([WriteState::SLICE, WriteState::SLICE], WinsockLikeStream::$calls, 'no call once every byte is taken');
    }

    public function testAFullBufferTakesNothingAndIsNotAFailure(): void
    {
        WriteState::$sliced = true;
        $state = new WriteState(self::stream());
        $state->writeNow(str_repeat('z', 1 << 20));

        self::assertSame(0, $state->writeNow(str_repeat('z', 1 << 20)));
    }
}
