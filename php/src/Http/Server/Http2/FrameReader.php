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
        $this->buffer .= $bytes;
        $frames = [];
        while (strlen($this->buffer) >= 9) {
            $length = (ord($this->buffer[0]) << 16) | (ord($this->buffer[1]) << 8) | ord($this->buffer[2]);
            if ($length > $this->maxFrameSize) {
                throw new Http2Error(ErrorCode::FRAME_SIZE_ERROR, "a frame of {$length} bytes, over the {$this->maxFrameSize} allowed");
            }
            if (strlen($this->buffer) < 9 + $length) {
                break;
            }
            $stream = ((ord($this->buffer[5]) & 0x7F) << 24) | (ord($this->buffer[6]) << 16) | (ord($this->buffer[7]) << 8) | ord($this->buffer[8]);
            $frames[] = new Frame(ord($this->buffer[3]), ord($this->buffer[4]), $stream, substr($this->buffer, 9, $length));
            $this->buffer = substr($this->buffer, 9 + $length);
        }

        return $frames;
    }
}
