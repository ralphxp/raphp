<?php

declare(strict_types=1);

namespace Raphp\WebSocket\Internal;

use Raphp\WebSocket\WebSocketCloseCode;

/**
 * RFC 6455 frames, read push-based (bytes in, frames out), on either side: frames from a client must be masked, and
 * frames from a server must not be (P10.7); no extension is agreed, so the reserved bits must be clear; control frames are final and at most 125 bytes;
 * a frame longer than the message limit stops the connection (1009) before its payload is read.
 *
 * @internal
 */
final class Frames
{
    public const int CONTINUATION = 0;

    public const int TEXT = 1;

    public const int BINARY = 2;

    public const int CLOSE = 8;

    public const int PING = 9;

    public const int PONG = 10;

    private string $buffer = '';

    private bool $failed = false;

    /** @param bool $fromClient whether the frames read come from a client (masked), or from a server (not masked) */
    public function __construct(private readonly int $maxPayload, private readonly bool $fromClient = true) {}

    /**
     * @return list<array{bool, int, string}|array{int, string}> frames [final, opcode, payload], then possibly one
     *                                                                 refusal [close code, reason] after which nothing
     */
    public function feed(string $bytes): array
    {
        if ($this->failed) {
            return [];
        }
        $this->buffer .= $bytes;
        $out = [];
        while (strlen($this->buffer) >= 2) {
            $first = ord($this->buffer[0]);
            $second = ord($this->buffer[1]);
            $final = ($first & 0x80) !== 0;
            $opcode = $first & 0x0F;
            if (($first & 0x70) !== 0) {
                return $this->fail($out, WebSocketCloseCode::PROTOCOL_ERROR, 'a reserved bit is set, and no extension was agreed');
            }
            if (!in_array($opcode, [self::CONTINUATION, self::TEXT, self::BINARY, self::CLOSE, self::PING, self::PONG], true)) {
                return $this->fail($out, WebSocketCloseCode::PROTOCOL_ERROR, "an unknown opcode {$opcode}");
            }
            $masked = ($second & 0x80) !== 0;
            if ($masked !== $this->fromClient) {
                return $this->fail($out, WebSocketCloseCode::PROTOCOL_ERROR, $this->fromClient ? 'a client frame without a mask' : 'a server frame with a mask');
            }
            $maskBytes = $masked ? 4 : 0;
            $length = $second & 0x7F;
            $offset = 2;
            if ($length === 126) {
                if (strlen($this->buffer) < 4) {
                    break;
                }
                $length = (ord($this->buffer[2]) << 8) | ord($this->buffer[3]);
                $offset = 4;
            } elseif ($length === 127) {
                if (strlen($this->buffer) < 10) {
                    break;
                }
                if ((ord($this->buffer[2]) & 0x80) !== 0) {
                    return $this->fail($out, WebSocketCloseCode::PROTOCOL_ERROR, 'a frame length with its top bit set');
                }
                $length = 0;
                for ($i = 2; $i < 10; $i++) {
                    $length = ($length << 8) | ord($this->buffer[$i]);
                }
                $offset = 10;
            }
            if ($opcode >= self::CLOSE && (!$final || $length > 125)) {
                return $this->fail($out, WebSocketCloseCode::PROTOCOL_ERROR, 'a control frame must be final and at most 125 bytes');
            }
            if ($length > $this->maxPayload) {
                return $this->fail($out, WebSocketCloseCode::MESSAGE_TOO_LARGE, "a frame over the message limit of {$this->maxPayload} bytes");
            }
            if (strlen($this->buffer) < $offset + $maskBytes + $length) {
                break;
            }
            $payload = substr($this->buffer, $offset + $maskBytes, $length);
            if ($masked) {
                $payload ^= str_repeat(substr($this->buffer, $offset, 4), intdiv($length, 4) + 1);
            }
            $this->buffer = substr($this->buffer, $offset + $maskBytes + $length);
            $out[] = [$final, $opcode, $payload];
        }

        return $out;
    }

    /**
     * A frame, the whole payload in one: from a server never masked, from a client always, with a fresh random mask
     * (RFC 6455 5.3).
     */
    public static function encode(int $opcode, string $payload, bool $mask = false): string
    {
        $length = strlen($payload);
        $head = chr((0x80 | $opcode) & 0xFF);
        $flag = $mask ? 0x80 : 0;
        if ($length < 126) {
            $head .= chr(($flag | $length) & 0xFF);
        } elseif ($length < 65_536) {
            $head .= chr($flag | 126) . pack('n', $length);
        } else {
            $head .= chr($flag | 127) . pack('J', $length);
        }
        if (!$mask) {
            return $head . $payload;
        }
        $key = random_bytes(4);

        return $head . $key . ($payload ^ str_repeat($key, intdiv($length, 4) + 1));
    }

    /**
     * @param list<array{bool, int, string}|array{int, string}> $out
     *
     * @return list<array{bool, int, string}|array{int, string}>
     */
    private function fail(array $out, int $code, string $reason): array
    {
        $this->failed = true;
        $this->buffer = '';
        $out[] = [$code, $reason];

        return $out;
    }
}
