<?php

declare(strict_types=1);

namespace Raphp\Tests\WebSocket;

use Closure;
use Psr\Log\NullLogger;

use function Raphp\Async\async;
use function Raphp\Async\delay;

use Raphp\Async\TimeoutCancellation;
use Raphp\Http\HttpServer;
use Raphp\Network\SocketNetwork;
use Raphp\Socket\Socket;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\WebSocket\WebSocketClient;
use Raphp\WebSocket\WebSocketCloseCode;
use Raphp\WebSocket\WebSocketClosedException;
use Raphp\WebSocket\WebSocketEndpoint;
use Raphp\WebSocket\WebSocketLimits;

/**
 * Raphp's WebSocket server (plan P10.4e, D95) spoken to in hand-made frames over a raw socket: what a well-behaved
 * client never sends, and the handshake's checks.
 */
final class WebSocketServerTest extends AsyncTestCase
{
    private ?HttpServer $server = null;

    private string $address = '';

    /** @var \WeakMap<Socket, string> bytes read past what was taken, per socket */
    private \WeakMap $buffers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buffers = new \WeakMap();
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        parent::tearDown();
    }

    public function testAPingIsAnsweredWithAPong(): void
    {
        $this->start(self::drain(...));
        $socket = $this->open();

        $socket->write(self::frame(0x9, 'are you there'));

        self::assertSame([0xA, 'are you there'], $this->readFrame($socket));
    }

    public function testAPeerThatKeepsSendingIsNotTakenForSilent(): void
    {
        $this->start(self::drain(...), new WebSocketLimits(heartbeatSeconds: 1, missedPings: 1, closeSeconds: 0.5));
        $socket = $this->open();

        for ($i = 0; $i < 6; $i++) { // three seconds: a silent peer is closed after about two
            $socket->write(self::frame(0xA, 'still here'));
            delay(0.5);
        }

        $socket->write(self::frame(0x9, 'and alive'));
        do {
            $frame = $this->readFrame($socket); // the server's own pings come first
        } while ($frame !== null && $frame[0] === 0x9);
        self::assertSame([0xA, 'and alive'], $frame, 'the connection is still open');
    }

    public function testProtocolErrorsAreClosedWithTheirCodes(): void
    {
        $this->start(self::drain(...));
        $cases = [
            'text that is not UTF-8' => [self::frame(0x1, "\xC3\x28"), WebSocketCloseCode::INCONSISTENT_FRAME_DATA_TYPE],
            'a continuation with nothing to continue' => [self::frame(0x0, 'stray'), WebSocketCloseCode::PROTOCOL_ERROR],
            'a new message inside a fragmented one' => [self::frame(0x1, 'first', final: false) . self::frame(0x1, 'second'), WebSocketCloseCode::PROTOCOL_ERROR],
        ];
        foreach ($cases as $name => [$wire, $code]) {
            $socket = $this->open();
            $socket->write($wire);
            $close = $this->readFrame($socket);
            self::assertNotNull($close, $name);
            self::assertSame(0x8, $close[0], $name);
            self::assertSame($code, unpack('n', $close[1])[1] ?? null, $name);
            // the server fails the connection: it ends TCP itself, without waiting for an answer (RFC 6455 7.1.7)
            $until = new TimeoutCancellation(1.0); // closeSeconds is 3
            $rest = '';
            while (($chunk = $socket->read($until)) !== null) {
                $rest .= $chunk;
            }
            self::assertSame('', $rest, $name);
        }
    }

    public function testAHandlerThatDoesNotReadStopsTheServerReading(): void
    {
        $this->start(static function (WebSocketClient $client): void {
            delay(0.5);
            while ($client->receive() !== null) {
            }
        }, new WebSocketLimits(bytesPerSecond: 1 << 30)); // no rate limit: only the backpressure may hold the client
        $socket = $this->open();
        /** @var \ArrayObject<int, bool> $done */
        $done = new \ArrayObject();
        async(static function () use ($socket, $done): void {
            $message = self::frame(0x2, str_repeat('x', 65_536));
            for ($i = 0; $i < 300; $i++) { // 19 MiB
                $socket->write($message);
            }
            $done[] = true;
        });

        delay(0.3);

        self::assertCount(0, $done, 'the client waits: the server holds a few messages, not all of them');
        $this->eventually(static fn(): bool => count($done) === 1, 10.0);
        self::assertCount(1, $done, 'and goes on once the handler reads');
    }

    public function testSendingWhileClosingFails(): void
    {
        /** @var \ArrayObject<int, string> $outcome */
        $outcome = new \ArrayObject();
        $this->start(static function (WebSocketClient $client) use ($outcome): void {
            async(static fn() => $client->close());
            delay(0); // the close has begun: its frame is on its way, the answer not yet in
            try {
                $client->sendText('too late');
                $outcome[] = 'sent';
            } catch (WebSocketClosedException) {
                $outcome[] = 'refused';
            }
        });
        $socket = $this->open();

        $this->eventually(static fn(): bool => count($outcome) === 1);
        self::assertSame(['refused'], $outcome->getArrayCopy());
        self::assertSame(0x8, $this->readFrame($socket)[0] ?? null, 'only the close frame went out');
    }

    public function testTheHandshakeIsChecked(): void
    {
        $this->start(self::drain(...));
        $key = base64_encode(random_bytes(16));
        $cases = [
            "Sec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 8" => '426',
            'Sec-WebSocket-Key: ' . base64_encode(random_bytes(8)) . "\r\nSec-WebSocket-Version: 13" => '400',
            "Sec-WebSocket-Key: not base64!\r\nSec-WebSocket-Version: 13" => '400',
        ];
        foreach ($cases as $headers => $status) {
            $socket = (new SocketNetwork())->connect("tcp://{$this->address}");
            $socket->write("GET /ws HTTP/1.1\r\nHost: test\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n{$headers}\r\n\r\n");
            $answer = '';
            while (($chunk = $socket->read(new TimeoutCancellation(5.0))) !== null) {
                $answer .= $chunk;
            }
            self::assertStringStartsWith("HTTP/1.1 {$status} ", $answer, $headers);
            if ($status === '426') {
                self::assertStringContainsString("sec-websocket-version: 13\r\n", $answer);
            }
        }
    }

    /** @param Closure(WebSocketClient): void $handler */
    private function start(Closure $handler, WebSocketLimits $limits = new WebSocketLimits()): void
    {
        $server = new HttpServer(new NullLogger());
        $server->websocket('/ws', new WebSocketEndpoint(new NullLogger(), $handler, limits: $limits));
        $server->expose('127.0.0.1:0');
        $server->start();
        $this->server = $server;
        $this->address = $server->addresses()[0];
    }

    private static function drain(WebSocketClient $client): void
    {
        while ($client->receive() !== null) {
        }
    }

    /** A connection past its handshake. */
    private function open(): Socket
    {
        $socket = (new SocketNetwork())->connect("tcp://{$this->address}");
        $key = base64_encode(random_bytes(16));
        $socket->write("GET /ws HTTP/1.1\r\nHost: test\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\n\r\n");
        $answer = '';
        while (!str_contains($answer, "\r\n\r\n")) {
            $answer .= $socket->read(new TimeoutCancellation(5.0)) ?? self::fail('no handshake answer');
        }
        self::assertStringStartsWith('HTTP/1.1 101 ', $answer);
        self::assertStringContainsString('sec-websocket-accept: ' . base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true)) . "\r\n", $answer);
        $this->buffers[$socket] = substr($answer, (int) strpos($answer, "\r\n\r\n") + 4); // frames that came with the answer

        return $socket;
    }

    /** A masked frame, as a client sends. */
    private static function frame(int $opcode, string $payload, bool $final = true): string
    {
        $mask = random_bytes(4);
        $length = strlen($payload);
        $head = chr((($final ? 0x80 : 0) | $opcode) & 0xFF);
        $head .= $length < 126 ? chr(0x80 | $length) : ($length < 65_536 ? chr(0x80 | 126) . pack('n', $length) : chr(0x80 | 127) . pack('J', $length));

        return $head . $mask . ($payload ^ str_repeat($mask, intdiv($length, 4) + 1));
    }

    /** @return array{int, string}|null the next frame from the server (opcode, payload); null at the end */
    private function readFrame(Socket $socket): ?array
    {
        $buffer = $this->buffers[$socket] ?? '';
        while (true) {
            if (strlen($buffer) >= 2) {
                $length = ord($buffer[1]) & 0x7F;
                $offset = 2;
                if ($length === 126 && strlen($buffer) >= 4) {
                    $length = (ord($buffer[2]) << 8) | ord($buffer[3]);
                    $offset = 4;
                }
                if ($length < 126 && strlen($buffer) >= $offset + $length) {
                    $this->buffers[$socket] = substr($buffer, $offset + $length);

                    return [ord($buffer[0]) & 0x0F, substr($buffer, $offset, $length)];
                }
            }
            $chunk = $socket->read(new TimeoutCancellation(5.0));
            if ($chunk === null) {
                return null;
            }
            $buffer .= $chunk;
        }
    }
}
