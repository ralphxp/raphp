<?php

declare(strict_types=1);

namespace Raphp\Http\Server\Http2;

/**
 * Reads HTTP/2 frames push-based: bytes in, whole frames out. A frame longer than the size this side allows
 * (SETTINGS_MAX_FRAME_SIZE) is a FRAME_SIZE_ERROR before its payload is read.
 *
 * @internal
 */
final class FrameReader
{
    private string $buffer = '';

    public function __construct(private int $maxFrameSize = 16_384) {}

    public function allow(int $maxFrameSize): void
    {
        $this->maxFrameSize = $maxFrameSize;
    }

    /**
     * @return list<Frame>
     *
     * @throws Http2Error a FRAME_SIZE_ERROR
     */
    public function feed(string $bytes): array
    {
        $buffer = $this->buffer . $bytes;
        $frames = [];
        $at = 0; // an offset: the rest is cut off once, not after every frame (F118)
        $size = strlen($buffer);
        while ($size - $at >= 9) {
            $length = (ord($buffer[$at]) << 16) | (ord($buffer[$at + 1]) << 8) | ord($buffer[$at + 2]);
            if ($length > $this->maxFrameSize) {
                throw new Http2Error(ErrorCode::FRAME_SIZE_ERROR, "a frame of {$length} bytes, over the {$this->maxFrameSize} allowed");
            }
            if ($size - $at < 9 + $length) {
                break;
            }
            $stream = ((ord($buffer[$at + 5]) & 0x7F) << 24) | (ord($buffer[$at + 6]) << 16) | (ord($buffer[$at + 7]) << 8) | ord($buffer[$at + 8]);
            $frames[] = new Frame(ord($buffer[$at + 3]), ord($buffer[$at + 4]), $stream, substr($buffer, $at + 9, $length));
            $at += 9 + $length;
        }
        $this->buffer = substr($buffer, $at);

        return $frames;
    }
}
