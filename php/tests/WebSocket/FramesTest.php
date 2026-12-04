<?php

declare(strict_types=1);

namespace Raphp\Tests\WebSocket;

use PHPUnit\Framework\TestCase;
use Raphp\WebSocket\Internal\Frames;
use Raphp\WebSocket\WebSocketCloseCode;

/** RFC 6455 frames as the server reads and writes them (plan P10.4e). */
final class FramesTest extends TestCase
{
    public function testMaskedFramesOfEverySizeCutAnywhere(): void
    {
        $payloads = ['', 'hi', str_repeat('a', 125), str_repeat('b', 126), str_repeat('c', 65_535), str_repeat('d', 65_536)];
        $wire = '';
        foreach ($payloads as $i => $payload) {
            $wire .= self::masked($i === 0 ? Frames::PING : Frames::TEXT, $payload, final: $i !== 2);
        }
        $whole = (new Frames(1 << 20))->feed($wire);
        $cut = new Frames(1 << 20);
        $pieces = [];
        foreach (str_split($wire, 7) as $piece) {
            array_push($pieces, ...$cut->feed($piece));
        }

        self::assertSame($whole, $pieces, 'the same frames however the bytes are cut');
        self::assertCount(6, $whole);
        foreach ($payloads as $i => $payload) {
            self::assertSame([$i !== 2, $i === 0 ? Frames::PING : Frames::TEXT, $payload], $whole[$i]);
        }
    }

    public function testWhatIsRefused(): void
    {
        $cases = [
            'no mask' => [chr(0x81) . chr(2) . 'hi', WebSocketCloseCode::PROTOCOL_ERROR],
            'a reserved bit' => [self::masked(Frames::TEXT, 'x', rsv: 0x40), WebSocketCloseCode::PROTOCOL_ERROR],
            'an unknown opcode' => [self::masked(3, 'x'), WebSocketCloseCode::PROTOCOL_ERROR],
            'a fragmented ping' => [self::masked(Frames::PING, 'x', final: false), WebSocketCloseCode::PROTOCOL_ERROR],
            'a long ping' => [self::masked(Frames::PING, str_repeat('x', 126)), WebSocketCloseCode::PROTOCOL_ERROR],
            'a frame over the limit' => [self::masked(Frames::BINARY, str_repeat('x', 101)), WebSocketCloseCode::MESSAGE_TOO_LARGE],
            'a length with its top bit set' => [chr(0x82) . chr(0x80 | 127) . "\x80" . str_repeat("\0", 7), WebSocketCloseCode::PROTOCOL_ERROR],
        ];
        foreach ($cases as $name => [$wire, $code]) {
            $frames = new Frames(100);
            $out = $frames->feed($wire);
            $refusal = end($out);
            self::assertIsArray($refusal, $name);
            self::assertCount(2, $refusal, $name);
            self::assertSame($code, $refusal[0], $name);
            self::assertSame([], $frames->feed(self::masked(Frames::TEXT, 'more')), "{$name}: nothing after a refusal");
        }
    }

    public function testFramesFromTheServerAreUnmasked(): void
    {
        self::assertSame("\x81\x02hi", Frames::encode(Frames::TEXT, 'hi'));
        self::assertSame("\x82\x7E\x00\x7E" . str_repeat('x', 126), Frames::encode(Frames::BINARY, str_repeat('x', 126)));
        self::assertSame("\x82\x7E\xFF\xFF", substr(Frames::encode(Frames::BINARY, str_repeat('x', 65_535)), 0, 4), 'the largest 16-bit length');
        self::assertSame("\x82\x7F" . pack('J', 65_536) . str_repeat('y', 65_536), Frames::encode(Frames::BINARY, str_repeat('y', 65_536)));
        self::assertSame("\x88\x02\x03\xE8", Frames::encode(Frames::CLOSE, pack('n', 1000)));
    }

    private static function masked(int $opcode, string $payload, bool $final = true, int $rsv = 0): string
    {
        $mask = random_bytes(4);
        $length = strlen($payload);
        $head = chr((($final ? 0x80 : 0) | $rsv | $opcode) & 0xFF);
        if ($length < 126) {
            $head .= chr(0x80 | $length);
        } elseif ($length < 65_536) {
            $head .= chr(0x80 | 126) . pack('n', $length);
        } else {
            $head .= chr(0x80 | 127) . pack('J', $length);
        }

        return $head . $mask . ($payload ^ str_repeat($mask, intdiv($length, 4) + 1));
    }
}
