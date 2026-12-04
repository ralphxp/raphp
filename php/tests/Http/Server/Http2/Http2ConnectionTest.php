<?php

declare(strict_types=1);

namespace Raphp\Tests\Http\Server\Http2;

use Closure;
use Psr\Log\NullLogger;

use function Raphp\Async\delay;

use Raphp\Async\TimeoutCancellation;
use Raphp\Http\Server\ClosureRequestHandler;
use Raphp\Http\Server\Http2\ErrorCode;
use Raphp\Http\Server\Http2\Frame;
use Raphp\Http\Server\Http2\FrameReader;
use Raphp\Http\Server\Http2\FrameWriter;
use Raphp\Http\Server\Http2\Hpack;
use Raphp\Http\Server\Http2\Http2Connection;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Http\Server\Server;
use Raphp\Http\ServerLimits;
use Raphp\Network\SocketNetwork;
use Raphp\Socket\Socket;
use Raphp\Stream\ReadableIterableStream;
use Raphp\Tests\Support\AsyncTestCase;

/**
 * Raphp's HTTP/2 (plan P10.6c) spoken to in frames over a raw socket: requests and responses, concurrent streams,
 * flow control, the protocol errors, and each limit against the known attacks.
 */
final class Http2ConnectionTest extends AsyncTestCase
{
    private ?Server $server = null;

    private string $address = '';

    /** @var \WeakMap<Socket, FrameReader> */
    private \WeakMap $readers;

    /** @var \WeakMap<Socket, list<Frame>> frames read but not taken yet */
    private \WeakMap $pending;

    protected function setUp(): void
    {
        parent::setUp();
        $this->readers = new \WeakMap();
        $this->pending = new \WeakMap();
        $this->start(static function (Request $request): Response {
            return match ($request->getUri()->getPath()) {
                '/slow' => (static function (): Response {
                    delay(0.1);

                    return new Response(200, [], 'slow');
                })(),
                '/echo' => new Response(200, [], 'got ' . $request->getBody()->buffer()),
                '/stream' => new Response(200, [], new ReadableIterableStream(['ab', 'cd', 'ef'])),
                default => new Response(200, ['x-protocol' => $request->getProtocolVersion()], 'hello ' . $request->getUri()->getPath() . ' ' . ($request->getHeader('cookie') ?? '')),
            };
        });
    }

    protected function tearDown(): void
    {
        $this->server?->stop(0.2);
        parent::tearDown();
    }

    public function testARequestAndItsResponse(): void
    {
        $socket = $this->open();
        $socket->write(FrameWriter::headers(1, Hpack::encode([[':method', 'GET'], [':scheme', 'http'], [':path', '/x'], [':authority', 'a'], ['cookie', 'a=1'], ['cookie', 'b=2']]), true, 16_384));

        [$headers, $body] = $this->response($socket, 1);

        self::assertSame('200', $headers[':status']);
        self::assertSame('2', $headers['x-protocol']);
        self::assertSame('hello /x a=1; b=2', $body, 'split cookies joined again');
    }

    public function testStreamsAreAnsweredEachInTurnOfTheirOwn(): void
    {
        $socket = $this->open();
        $socket->write(FrameWriter::headers(1, self::get('/slow'), true, 16_384) . FrameWriter::headers(3, self::get('/fast'), true, 16_384));

        $order = [];
        while (count($order) < 2) {
            $frame = $this->frame($socket);
            if ($frame->type === Frame::DATA && $frame->has(Frame::END_STREAM)) {
                $order[] = $frame->stream;
            }
        }
        self::assertSame([3, 1], $order, 'the fast one is not held behind the slow one');
    }

    public function testABodyComesThroughFlowControlBothWays(): void
    {
        $socket = $this->open([FrameWriter::SETTINGS_INITIAL_WINDOW_SIZE => 3]);
        $socket->write(FrameWriter::headers(1, Hpack::encode([[':method', 'POST'], [':scheme', 'http'], [':path', '/echo'], [':authority', 'a']]), false, 16_384)
            . FrameWriter::data(1, 'four', false, 16_384) . FrameWriter::data(1, 'more', true, 16_384));

        $first = $this->until($socket, static fn(Frame $frame): bool => $frame->type === Frame::DATA);
        self::assertSame('got', $first->payload, 'no more than the client\'s window of 3');
        $socket->write(FrameWriter::windowUpdate(1, 100) . FrameWriter::windowUpdate(0, 100));
        $rest = $this->until($socket, static fn(Frame $frame): bool => $frame->type === Frame::DATA);
        self::assertSame(' fourmore', $rest->payload);
        self::assertTrue($rest->has(Frame::END_STREAM));
    }

    public function testAStreamedResponseAndPing(): void
    {
        $socket = $this->open();
        $socket->write(FrameWriter::frame(Frame::PING, 0, 0, '12345678') . FrameWriter::headers(1, self::get('/stream'), true, 16_384));

        $ping = $this->until($socket, static fn(Frame $frame): bool => $frame->type === Frame::PING);
        self::assertSame(['12345678', Frame::ACK], [$ping->payload, $ping->flags]);
        self::assertSame('abcdef', $this->response($socket, 1)[1]);
    }

    /** @return iterable<string, array{Closure(): string, int}> */
    public static function connectionErrors(): iterable
    {
        yield 'a frame inside a header block' => [static fn(): string => FrameWriter::frame(Frame::HEADERS, 0, 1, self::get('/')) . FrameWriter::frame(Frame::PING, 0, 0, '12345678'), ErrorCode::PROTOCOL_ERROR];
        yield 'an even stream' => [static fn(): string => FrameWriter::headers(2, self::get('/'), true, 16_384), ErrorCode::PROTOCOL_ERROR];
        yield 'DATA on an idle stream' => [static fn(): string => FrameWriter::data(5, 'x', true, 16_384), ErrorCode::PROTOCOL_ERROR];
        yield 'a header block that is not HPACK' => [static fn(): string => FrameWriter::headers(1, "\xFF\xFF\xFF\xFF\xFF\x7F", true, 16_384), ErrorCode::COMPRESSION_ERROR];
        yield 'a connection window over 2^31-1' => [static fn(): string => FrameWriter::windowUpdate(0, 0x7FFFFFFF), ErrorCode::FLOW_CONTROL_ERROR];
        yield 'a window update of 0' => [static fn(): string => FrameWriter::windowUpdate(0, 0), ErrorCode::PROTOCOL_ERROR];
        yield 'a PUSH_PROMISE from a client' => [static fn(): string => FrameWriter::frame(Frame::PUSH_PROMISE, Frame::END_HEADERS, 1, "\x00\x00\x00\x02"), ErrorCode::PROTOCOL_ERROR];
        yield 'a PING flood' => [static fn(): string => str_repeat(FrameWriter::frame(Frame::PING, 0, 0, '12345678'), 300), ErrorCode::ENHANCE_YOUR_CALM];
        yield 'a CONTINUATION flood' => [static fn(): string => FrameWriter::frame(Frame::HEADERS, 0, 1, self::get('/')) . str_repeat(FrameWriter::frame(Frame::CONTINUATION, 0, 1, str_repeat("\x00", 1000)), 40), ErrorCode::ENHANCE_YOUR_CALM];
        yield 'rapid reset' => [static function (): string {
            $wire = '';
            for ($stream = 1; $stream < 2 * 250; $stream += 2) {
                $wire .= FrameWriter::headers($stream, self::get('/slow'), true, 16_384) . FrameWriter::rstStream($stream, ErrorCode::CANCEL);
            }

            return $wire;
        }, ErrorCode::ENHANCE_YOUR_CALM];
    }

    /** @param Closure(): string $wire */
    #[\PHPUnit\Framework\Attributes\DataProvider('connectionErrors')]
    public function testConnectionErrorsEndWithGoaway(Closure $wire, int $code): void
    {
        $socket = $this->open();
        $socket->write($wire());

        $goaway = $this->until($socket, static fn(Frame $frame): bool => $frame->type === Frame::GOAWAY);
        self::assertSame($code, unpack('N', $goaway->payload, 4)[1] ?? null, substr($goaway->payload, 8));
    }

    public function testAFirstFrameThatIsNotSettingsIsAProtocolError(): void
    {
        $socket = (new SocketNetwork())->connect("tcp://{$this->address}");
        $socket->write(Http2Connection::PREFACE . FrameWriter::frame(Frame::PING, 0, 0, '12345678'));

        $goaway = $this->until($socket, static fn(Frame $frame): bool => $frame->type === Frame::GOAWAY);
        self::assertSame(ErrorCode::PROTOCOL_ERROR, unpack('N', $goaway->payload, 4)[1] ?? null);
    }

    /** @return iterable<string, array{list<array{string, string}>}> */
    public static function malformed(): iterable
    {
        yield 'an uppercase name' => [[[':method', 'GET'], [':scheme', 'http'], [':path', '/'], [':authority', 'a'], ['X-Upper', 'a']]];
        yield 'a connection header' => [[[':method', 'GET'], [':scheme', 'http'], [':path', '/'], [':authority', 'a'], ['connection', 'close']]];
        yield 'te other than trailers' => [[[':method', 'GET'], [':scheme', 'http'], [':path', '/'], [':authority', 'a'], ['te', 'gzip']]];
        yield 'no :path' => [[[':method', 'GET'], [':scheme', 'http'], [':authority', 'a']]];
        yield 'a pseudo-header after a regular one' => [[[':method', 'GET'], [':authority', 'a'], ['accept', '*/*'], [':scheme', 'http'], [':path', '/']]];
        yield 'an unknown pseudo-header' => [[[':method', 'GET'], [':scheme', 'http'], [':path', '/'], [':authority', 'a'], [':protocol', 'x']]];
        yield 'a :path twice' => [[[':method', 'GET'], [':scheme', 'http'], [':path', '/'], [':authority', 'a'], [':path', '/']]];
    }

    /** @param list<array{string, string}> $fields */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformed')]
    public function testAMalformedRequestResetsItsStreamOnly(array $fields): void
    {
        $socket = $this->open();
        $socket->write(FrameWriter::headers(1, Hpack::encode($fields), true, 16_384));

        $reset = $this->until($socket, static fn(Frame $frame): bool => $frame->type === Frame::RST_STREAM);
        self::assertSame([1, ErrorCode::PROTOCOL_ERROR], [$reset->stream, unpack('N', $reset->payload)[1] ?? null]);
        $socket->write(FrameWriter::headers(3, self::get('/after'), true, 16_384));
        self::assertSame('hello /after ', $this->response($socket, 3)[1], 'the connection goes on');
    }

    public function testAContentLengthThatDiffersFromTheDataResetsTheStream(): void
    {
        $socket = $this->open();
        $socket->write(FrameWriter::headers(1, Hpack::encode([[':method', 'POST'], [':scheme', 'http'], [':path', '/echo'], [':authority', 'a'], ['content-length', '10']]), false, 16_384) . FrameWriter::data(1, 'short', true, 16_384));

        $reset = $this->until($socket, static fn(Frame $frame): bool => $frame->type === Frame::RST_STREAM);
        self::assertSame(ErrorCode::PROTOCOL_ERROR, unpack('N', $reset->payload)[1] ?? null);
    }

    public function testAStreamAnsweredBeforeItsRequestEndedIsStillCheckedThenItsDataRefused(): void
    {
        $socket = $this->open();
        // a GET whose stream the client leaves open: the server answers at once
        $socket->write(FrameWriter::headers(1, self::get('/early'), false, 16_384));
        self::assertSame('hello /early ', $this->response($socket, 1)[1]);

        // the stream is kept: a window over 2^31-1 on it is still a flow-control error (h2spec 6.9.1/3)
        $socket->write(FrameWriter::windowUpdate(1, 0x7FFFFFFF) . FrameWriter::windowUpdate(1, 0x7FFFFFFF));
        $reset = $this->until($socket, static fn(Frame $frame): bool => $frame->type === Frame::RST_STREAM);
        self::assertSame([1, ErrorCode::FLOW_CONTROL_ERROR], [$reset->stream, unpack('N', $reset->payload)[1] ?? null]);

        // more of a body the response did not wait for is refused without error
        $socket->write(FrameWriter::headers(3, self::get('/early'), false, 16_384));
        $this->response($socket, 3);
        $socket->write(FrameWriter::data(3, 'unwanted', false, 16_384));
        $reset = $this->until($socket, static fn(Frame $frame): bool => $frame->type === Frame::RST_STREAM);
        self::assertSame([3, ErrorCode::NO_ERROR], [$reset->stream, unpack('N', $reset->payload)[1] ?? null]);

        // one the client ends is closed, and the connection carries on
        $socket->write(FrameWriter::headers(5, self::get('/early'), false, 16_384));
        $this->response($socket, 5);
        $socket->write(FrameWriter::data(5, '', true, 16_384) . FrameWriter::headers(7, self::get('/next'), true, 16_384));
        self::assertSame('hello /next ', $this->response($socket, 7)[1]);
    }

    public function testAnsweredStreamsTheClientEndsFreeTheirPlaces(): void
    {
        $socket = $this->open();
        for ($stream = 1; $stream <= 2 * Http2Connection::MAX_STREAMS + 1; $stream += 2) {
            $socket->write(FrameWriter::headers($stream, self::get('/early'), false, 16_384));
            $this->response($socket, $stream);
            $socket->write(FrameWriter::data($stream, '', true, 16_384));
        }
        $last = 2 * Http2Connection::MAX_STREAMS + 3;
        $socket->write(FrameWriter::headers($last, self::get('/last'), true, 16_384));

        self::assertSame('hello /last ', $this->response($socket, $last)[1]);
    }

    public function testAnAnsweredStreamDoesNotKeepAnIdleConnectionOpen(): void
    {
        $this->server?->stop();
        $this->start(static fn(): Response => new Response(200, [], 'early'), new ServerLimits(headerBytes: 16 * 1024, connectionTimeout: 1));
        foreach ([false, true] as $requestEnded) {
            $socket = $this->open();
            $socket->write(FrameWriter::headers(1, self::get('/'), $requestEnded, 16_384));
            $this->response($socket, 1);
            $started = hrtime(true);

            // the idle time counts from the answer, not from a read begun while the request was being answered
            $goaway = $this->until($socket, static fn(Frame $frame): bool => $frame->type === Frame::GOAWAY);
            self::assertStringEndsWith('idle', $goaway->payload);
            self::assertLessThan(3.0, (hrtime(true) - $started) / 1e9);
        }
    }

    public function testStreamsOverTheLimitAreRefused(): void
    {
        $socket = $this->open();
        $wire = '';
        for ($stream = 1; $stream <= 2 * Http2Connection::MAX_STREAMS + 1; $stream += 2) {
            $wire .= FrameWriter::headers($stream, self::get('/slow'), true, 16_384);
        }
        $socket->write($wire);

        $reset = $this->until($socket, static fn(Frame $frame): bool => $frame->type === Frame::RST_STREAM);
        self::assertSame([2 * Http2Connection::MAX_STREAMS + 1, ErrorCode::REFUSED_STREAM], [$reset->stream, unpack('N', $reset->payload)[1] ?? null]);
    }

    public function testCurlSpeaksItInTheClear(): void
    {
        $runner = new \Raphp\Process\ProcessRunner(); // not blocking: the server answering curl is in this process
        try {
            $version = $runner->run(['curl', '--version'], timeout: 10.0);
        } catch (\Raphp\Process\CommandException) {
            self::markTestSkipped('curl is not installed');
        }
        if (!str_contains($version->stdout, 'HTTP2')) {
            self::markTestSkipped('curl without HTTP/2');
        }
        $result = $runner->run(['curl', '-s', '--http2-prior-knowledge', "http://{$this->address}/curl"], timeout: 10.0);
        self::assertSame('hello /curl ', $result->stdout, $result->stderr);
    }

    /** @param Closure(Request): Response $handler */
    private function start(Closure $handler, ServerLimits $limits = new ServerLimits(headerBytes: 16 * 1024)): void
    {
        $this->server = new Server(new NullLogger(), $limits);
        $this->server->expose('tcp://127.0.0.1:0');
        $this->server->start(new ClosureRequestHandler($handler));
        $this->address = (string) $this->server->getAddresses()[0];
    }

    /** @param array<int, int> $settings the client's */
    private function open(array $settings = [], bool $settingsFirst = true): Socket
    {
        $socket = (new SocketNetwork())->connect("tcp://{$this->address}");
        $socket->write(Http2Connection::PREFACE . ($settingsFirst ? FrameWriter::settings($settings) : ''));
        $this->until($socket, static fn(Frame $frame): bool => $frame->type === Frame::SETTINGS && !$frame->has(Frame::ACK));

        return $socket;
    }

    private static function get(string $path): string
    {
        return Hpack::encode([[':method', 'GET'], [':scheme', 'http'], [':path', $path], [':authority', 'a']]);
    }

    /** @param Closure(Frame): bool $match the first frame that matches; the others before it are dropped */
    private function until(Socket $socket, Closure $match): Frame
    {
        while (true) {
            $frame = $this->frame($socket);
            if ($match($frame)) {
                return $frame;
            }
        }
    }

    private function frame(Socket $socket): Frame
    {
        $pending = $this->pending[$socket] ?? [];
        while ($pending === []) {
            $bytes = $socket->read(new TimeoutCancellation(5.0)) ?? self::fail('the server closed the connection');
            $this->readers[$socket] ??= new FrameReader(1 << 20);
            $pending = $this->readers[$socket]->feed($bytes);
        }
        $frame = array_shift($pending);
        $this->pending[$socket] = $pending;

        return $frame ?? self::fail('no frame');
    }

    /** @return array{array<string, string>, string} the response's headers and body on a stream */
    private function response(Socket $socket, int $stream): array
    {
        $hpack = new Hpack();
        $headers = [];
        $body = '';
        while (true) {
            $frame = $this->frame($socket);
            if ($frame->stream !== $stream) {
                continue;
            }
            if ($frame->type === Frame::HEADERS) {
                foreach ($hpack->decode($frame->payload) as [$name, $value]) {
                    $headers[$name] = $value;
                }
            } elseif ($frame->type === Frame::DATA) {
                $body .= $frame->payload;
            }
            if ($frame->has(Frame::END_STREAM)) {
                return [$headers, $body];
            }
        }
    }
}
