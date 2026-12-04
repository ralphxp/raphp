<?php

declare(strict_types=1);

namespace Raphp\Tests\Http\Server\Http2;

use PHPUnit\Framework\TestCase;
use Raphp\Http\Server\Http2\ErrorCode;
use Raphp\Http\Server\Http2\Frame;
use Raphp\Http\Server\Http2\FrameReader;
use Raphp\Http\Server\Http2\FrameWriter;
use Raphp\Http\Server\Http2\Http2Error;

/** HTTP/2 frames read and written (plan P10.6b). */
final class FramesTest extends TestCase
{
    public function testFramesReadHoweverTheBytesAreCut(): void
    {
        $wire = FrameWriter::settings([FrameWriter::SETTINGS_MAX_CONCURRENT_STREAMS => 100]) . FrameWriter::headers(1, str_repeat('h', 40), true, 16)
            . FrameWriter::data(3, 'hello world', true, 4) . FrameWriter::windowUpdate(0, 65_535) . FrameWriter::rstStream(5, ErrorCode::CANCEL)
            . FrameWriter::goaway(7, ErrorCode::NO_ERROR, 'bye') . FrameWriter::pingAck('12345678') . FrameWriter::settingsAck();
        $whole = (new FrameReader())->feed($wire);
        $reader = new FrameReader();
        $pieces = [];
        foreach (str_split($wire, 5) as $piece) {
            array_push($pieces, ...$reader->feed($piece));
        }

        self::assertEquals($whole, $pieces);
        self::assertSame(
            [[Frame::SETTINGS, 0, 0], [Frame::HEADERS, Frame::END_STREAM, 1], [Frame::CONTINUATION, 0, 1], [Frame::CONTINUATION, Frame::END_HEADERS, 1],
                [Frame::DATA, 0, 3], [Frame::DATA, 0, 3], [Frame::DATA, Frame::END_STREAM, 3], [Frame::WINDOW_UPDATE, 0, 0],
                [Frame::RST_STREAM, 0, 5], [Frame::GOAWAY, 0, 0], [Frame::PING, Frame::ACK, 0], [Frame::SETTINGS, Frame::ACK, 0]],
            array_map(static fn(Frame $frame): array => [$frame->type, $frame->flags, $frame->stream], $whole),
        );
        self::assertTrue($whole[1]->has(Frame::END_STREAM), 'END_STREAM on the HEADERS frame, END_HEADERS on the last CONTINUATION');
        self::assertSame('hell', $whole[4]->payload);
        self::assertSame(pack('nN', FrameWriter::SETTINGS_MAX_CONCURRENT_STREAMS, 100), $whole[0]->payload);
        self::assertSame(pack('NN', 7, ErrorCode::NO_ERROR) . 'bye', $whole[9]->payload);
    }

    public function testTheReservedBitIsIgnoredAndALargeFrameIsRefused(): void
    {
        $frames = (new FrameReader())->feed("\x00\x00\x00\x06\x00\x80\x00\x00\x03" . "\x00\x00\x08\x06\x00\x00\x00\x00\x00" . '12345678');
        self::assertSame(3, $frames[0]->stream, 'the reserved bit is not part of the stream id');
        self::assertSame(Frame::PING, $frames[1]->type);

        $reader = new FrameReader(16_384);
        try {
            $reader->feed("\x00\x40\x01\x00\x00\x00\x00\x00\x01"); // 16,385 bytes announced
            self::fail('a frame over the size took');
        } catch (Http2Error $error) {
            self::assertSame(ErrorCode::FRAME_SIZE_ERROR, $error->errorCode);
        }
        $reader = new FrameReader(16_384);
        $reader->allow(20_000);
        self::assertSame([], $reader->feed("\x00\x40\x01\x00\x00\x00\x00\x00\x01"), 'allowed after SETTINGS_MAX_FRAME_SIZE: waits for the payload');
    }

    public function testAnEmptyBodyIsOneFrame(): void
    {
        $frames = (new FrameReader())->feed(FrameWriter::data(1, '', true, 16_384) . FrameWriter::headers(1, '', false, 16_384));

        self::assertCount(2, $frames);
        self::assertSame(['', Frame::END_STREAM], [$frames[0]->payload, $frames[0]->flags]);
        self::assertSame(Frame::END_HEADERS, $frames[1]->flags);
    }
}
