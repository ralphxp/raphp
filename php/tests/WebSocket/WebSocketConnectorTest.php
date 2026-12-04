<?php

declare(strict_types=1);

namespace Raphp\Tests\WebSocket;

use Closure;

use function Raphp\Async\async;

use Raphp\Async\TimeoutCancellation;
use Raphp\Network\NetworkException;
use Raphp\Network\SocketNetwork;
use Raphp\Socket\ServerSocket;
use Raphp\Socket\Socket;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\WebSocket\WebSocketCloseCode;
use Raphp\WebSocket\WebSocketConnector;

/**
 * Raphp's WebSocket client (plan P10.7) against a server of the test's own that answers the handshake as it is told:
 * what the client must refuse, and what it must send.
 */
final class WebSocketConnectorTest extends AsyncTestCase
{
    private ?ServerSocket $listener = null;

    protected function tearDown(): void
    {
        $this->listener?->close();
        parent::tearDown();
    }

    /** @return iterable<string, array{Closure(string): string, string}> */
    public static function badAnswers(): iterable
    {
        yield 'not 101' => [static fn(string $accept): string => "HTTP/1.1 403 Forbidden\r\ncontent-length: 0\r\n\r\n", 'the server answered 403 Forbidden, not 101'];
        yield 'a wrong accept' => [static fn(string $accept): string => "HTTP/1.1 101 Switching Protocols\r\nupgrade: websocket\r\nconnection: Upgrade\r\nsec-websocket-accept: d3Jvbmc=\r\n\r\n", 'does not answer the key'];
        yield 'an extension not asked for' => [static fn(string $accept): string => "HTTP/1.1 101 Switching Protocols\r\nupgrade: websocket\r\nconnection: Upgrade\r\nsec-websocket-accept: {$accept}\r\nsec-websocket-extensions: permessage-deflate\r\n\r\n", 'an extension that was not asked for'];
        yield 'not an upgrade to WebSocket' => [static fn(string $accept): string => "HTTP/1.1 101 Switching Protocols\r\nupgrade: h2c\r\nconnection: Upgrade\r\nsec-websocket-accept: {$accept}\r\n\r\n", 'something other than WebSocket'];
        yield 'not HTTP' => [static fn(string $accept): string => "SSH-2.0-OpenSSH\r\n\r\n", 'not HTTP/1.1'];
        yield 'a head that never ends' => [static fn(string $accept): string => 'HTTP/1.1 101 OK' . str_repeat("\r\nx-a: b", 3000), 'over 16384 bytes'];
    }

    /** @param Closure(string): string $answer given the right accept value */
    #[\PHPUnit\Framework\Attributes\DataProvider('badAnswers')]
    public function testAnAnswerThatIsNotAWebSocketHandshakeIsRefused(Closure $answer, string $why): void
    {
        $url = $this->server(static function (Socket $socket, string $accept) use ($answer): void {
            $socket->write($answer($accept));
        });
        try {
            (new WebSocketConnector(connectTimeout: 5.0))->connect($url);
            self::fail('connected');
        } catch (NetworkException $error) {
            self::assertStringStartsWith("cannot open a WebSocket to \"{$url}\": ", $error->getMessage());
            self::assertStringContainsString($why, $error->getMessage());
        }
    }

    public function testTheHandshakeSentAndTheFramesMasked(): void
    {
        /** @var \ArrayObject<string, string> $seen */
        $seen = new \ArrayObject();
        $url = $this->server(static function (Socket $socket, string $accept, string $request) use ($seen): void {
            $seen['request'] = $request;
            // the answer and a first frame in one write: the frame must not be lost
            $socket->write("HTTP/1.1 101 Switching Protocols\r\nupgrade: websocket\r\nconnection: Upgrade\r\nsec-websocket-accept: {$accept}\r\n\r\n\x81\x05hello");
            $frame = '';
            while (strlen($frame) < 2 + 4 + 2) {
                $frame .= $socket->read() ?? throw new \RuntimeException('closed before the frame');
            }
            $seen['frame'] = $frame;
        }, '/chat?room=1');
        $connection = (new WebSocketConnector())->connect($url, ['origin' => 'https://app.test']);

        self::assertSame('hello', $connection->receive(new TimeoutCancellation(5.0))?->buffer(), 'a frame that came with the answer');
        $connection->sendText('hi');
        $this->eventually(static fn(): bool => isset($seen['frame']));
        $request = $seen['request'] ?? '';
        self::assertStringStartsWith("GET /chat?room=1 HTTP/1.1\r\n", $request);
        self::assertStringContainsString("\r\norigin: https://app.test\r\n", $request);
        self::assertStringContainsString("\r\nsec-websocket-version: 13\r\n", $request);
        $frame = $seen['frame'] ?? '';
        self::assertGreaterThanOrEqual(8, strlen($frame));
        self::assertSame(0x81, ord($frame[0]));
        self::assertSame(0x82, ord($frame[1]), 'masked, 2 bytes');
        self::assertSame('hi', substr($frame, 6, 2) ^ substr($frame, 2, 2), 'the payload under its mask');
        self::assertSame('upgrade', strtolower((string) $connection->getResponseHeader('Connection')));
    }

    public function testAMaskedFrameFromTheServerIsAProtocolError(): void
    {
        $url = $this->server(static function (Socket $socket, string $accept): void {
            $socket->write("HTTP/1.1 101 Switching Protocols\r\nupgrade: websocket\r\nconnection: Upgrade\r\nsec-websocket-accept: {$accept}\r\n\r\n\x81\x85abcd" . ('hello' ^ 'abcda'));
            while ($socket->read() !== null) {
            }
        });
        $connection = (new WebSocketConnector())->connect($url);

        self::assertNull($connection->receive(new TimeoutCancellation(5.0)));
        self::assertSame(WebSocketCloseCode::PROTOCOL_ERROR, $connection->getCloseInfo()->getCode());
    }

    public function testHeadersThatWouldSplitTheRequestAreRefused(): void
    {
        $url = $this->server(static function (): void {});
        try {
            (new WebSocketConnector(connectTimeout: 2.0))->connect($url, ['x-a' => "b\r\nx-injected: 1"]);
            self::fail('the header was sent');
        } catch (NetworkException $error) {
            self::assertStringContainsString('the handshake header x-a is not valid', $error->getMessage());
        }
    }

    /** @param Closure(Socket, string, string): void $serve given the socket, the right accept value and the request */
    private function server(Closure $serve, string $path = '/'): string
    {
        $listener = (new SocketNetwork())->listen('tcp://127.0.0.1:0');
        $this->listener = $listener;
        async(static function () use ($listener, $serve): void {
            $socket = $listener->accept();
            if ($socket === null) {
                return;
            }
            $request = '';
            while (!str_contains($request, "\r\n\r\n")) {
                $chunk = $socket->read();
                if ($chunk === null) {
                    return; // the client gave up before its request was whole
                }
                $request .= $chunk;
            }
            preg_match('/sec-websocket-key: (\S+)/i', $request, $key);
            $serve($socket, base64_encode(sha1(($key[1] ?? '') . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true)), $request);
        });

        return 'ws://' . $listener->getAddress() . $path;
    }
}
