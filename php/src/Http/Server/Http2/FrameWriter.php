<?php

declare(strict_types=1);

namespace Raphp\Http\Server\Http2;

/**
 * Writes the HTTP/2 frames the server sends (RFC 9113 6).
 *
 * @internal
 */
final class FrameWriter
{
    public const int SETTINGS_HEADER_TABLE_SIZE = 0x1;

    public const int SETTINGS_ENABLE_PUSH = 0x2;

    public const int SETTINGS_MAX_CONCURRENT_STREAMS = 0x3;

    public const int SETTINGS_INITIAL_WINDOW_SIZE = 0x4;

    public const int SETTINGS_MAX_FRAME_SIZE = 0x5;

    public const int SETTINGS_MAX_HEADER_LIST_SIZE = 0x6;

    private function __construct() {}

    public static function frame(int $type, int $flags, int $stream, string $payload = ''): string
    {
        $length = strlen($payload);

        return chr(($length >> 16) & 0xFF) . chr(($length >> 8) & 0xFF) . chr($length & 0xFF) . chr($type & 0xFF) . chr($flags & 0xFF) . pack('N', $stream & 0x7FFFFFFF) . $payload;
    }

    /** @param array<int, int> $settings identifier => value */
    public static function settings(array $settings): string
    {
        $payload = '';
        foreach ($settings as $identifier => $value) {
            $payload .= pack('nN', $identifier, $value);
        }

        return self::frame(Frame::SETTINGS, 0, 0, $payload);
    }

    public static function settingsAck(): string
    {
        return self::frame(Frame::SETTINGS, Frame::ACK, 0);
    }

    public static function pingAck(string $opaque): string
    {
        return self::frame(Frame::PING, Frame::ACK, 0, $opaque);
    }

    /**
     * A header block in a HEADERS frame and as many CONTINUATION frames as the peer's frame size needs.
     *
     * @param positive-int $maxFrameSize
     */
    public static function headers(int $stream, string $block, bool $endStream, int $maxFrameSize): string
    {
        $pieces = $block === '' ? [''] : str_split($block, $maxFrameSize);
        $out = '';
        $last = count($pieces) - 1;
        foreach ($pieces as $i => $piece) {
            $flags = ($i === $last ? Frame::END_HEADERS : 0) | ($i === 0 && $endStream ? Frame::END_STREAM : 0);
            $out .= self::frame($i === 0 ? Frame::HEADERS : Frame::CONTINUATION, $flags, $stream, $piece);
        }

        return $out;
    }

    /**
     * Data in frames of at most the peer's frame size; the last carries END_STREAM when asked.
     *
     * @param positive-int $maxFrameSize
     */
    public static function data(int $stream, string $data, bool $endStream, int $maxFrameSize): string
    {
        $pieces = $data === '' ? [''] : str_split($data, $maxFrameSize);
        $out = '';
        $last = count($pieces) - 1;
        foreach ($pieces as $i => $piece) {
            $out .= self::frame(Frame::DATA, $i === $last && $endStream ? Frame::END_STREAM : 0, $stream, $piece);
        }

        return $out;
    }

    public static function windowUpdate(int $stream, int $increment): string
    {
        return self::frame(Frame::WINDOW_UPDATE, 0, $stream, pack('N', $increment & 0x7FFFFFFF));
    }

    public static function rstStream(int $stream, int $errorCode): string
    {
        return self::frame(Frame::RST_STREAM, 0, $stream, pack('N', $errorCode));
    }

    public static function goaway(int $lastStream, int $errorCode, string $debug = ''): string
    {
        return self::frame(Frame::GOAWAY, 0, 0, pack('NN', $lastStream & 0x7FFFFFFF, $errorCode) . $debug);
    }
}
