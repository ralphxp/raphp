<?php

declare(strict_types=1);

namespace Raphp\Http\Client\Internal;

use function Raphp\Async\async;

use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Async\CompositeCancellation;
use Raphp\Async\TimeoutCancellation;
use Raphp\Http\Client\ParseException;
use Raphp\Http\Client\Request;
use Raphp\Http\Client\Response;
use Raphp\Http\Client\ResponseBody;
use Raphp\Http\Client\TimeoutException;
use Raphp\Http\ClientLimits;
use Raphp\Http\Server\Http2\ErrorCode;
use Raphp\Http\Server\Http2\Frame;
use Raphp\Http\Server\Http2\FrameReader;
use Raphp\Http\Server\Http2\FrameWriter;
use Raphp\Http\Server\Http2\Hpack;
use Raphp\Http\Server\Http2\HpackException;
use Raphp\Http\Server\Http2\Http2Error;
use Raphp\Socket\Socket;
use Raphp\Stream\ReadableStream;
use Raphp\Stream\StreamException;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;

/**
 * One HTTP/2 connection of the client (RFC 9113, plan P10.9b), agreed by ALPN: many requests at once, each on its own
 * stream, up to what the server allows. A body is taken from the server only as fast as it is read (flow control),
 * so a slow reader holds at most a stream's window. A body dropped before its end resets its stream, not the
 * connection. Idle, it closes after `$idleSeconds` and never keeps the program running.
 *
 * @internal
 */
final class Http2Connection
{
    private const string PREFACE = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n";

    /** What this side lets the server send on one stream before the caller reads it. */
    private const int STREAM_WINDOW = 262_144;

    /** And on the whole connection. */
    private const int CONNECTION_WINDOW = 16_777_216;

    private const int MAX_WINDOW = 0x7FFFFFFF;

    /** Taken from the pool's shared connections rather than made for this request. */
    public bool $reused = false;

    /** @var array<int, H2Stream> */
    private array $streams = [];

    private int $nextStream = 1;

    /** One until the server's SETTINGS say how many: a server may allow fewer than the usual 100. */
    private int $peerMaxStreams = 1;

    private int $peerInitialWindow = 65_535;

    private int $peerMaxFrameSize = 16_384;

    private int $sendWindow = 65_535;

    private int $receiveWindow = self::CONNECTION_WINDOW;

    private int $unacked = 0;

    private bool $settingsReceived = false;

    private bool $goingAway = false;

    private bool $done = false;

    /** @var array{int, int, string}|null stream, flags and the block so far, while CONTINUATION frames come */
    private ?array $continuing = null;

    /** @var list<Suspension<null>> */
    private array $waitingForWindow = [];

    private ?string $idleTimer = null;

    private readonly Hpack $hpack;

    private readonly FrameReader $reader;

    public function __construct(
        public readonly string $key,
        private readonly Socket $socket,
        private readonly ConnectionPool $pool,
        private readonly int $headerBytes,
        private readonly float $idleSeconds,
    ) {
        $this->hpack = new Hpack(4096, $headerBytes);
        $this->reader = new FrameReader();
        $this->write(self::PREFACE . FrameWriter::settings([
            FrameWriter::SETTINGS_ENABLE_PUSH => 0,
            FrameWriter::SETTINGS_INITIAL_WINDOW_SIZE => self::STREAM_WINDOW,
            FrameWriter::SETTINGS_MAX_HEADER_LIST_SIZE => $headerBytes,
        ]) . FrameWriter::windowUpdate(0, self::CONNECTION_WINDOW - 65_535));
        async($this->readFrames(...))->ignore();
        $this->idle();
    }

    public function isClosed(): bool
    {
        return $this->done || $this->socket->isClosed();
    }

    /** Whether the server's SETTINGS have come, so that its number of streams at once is known. */
    public function isSettled(): bool
    {
        return $this->settingsReceived || $this->isClosed();
    }

    /** Whether one more request may start on it now. */
    public function hasRoom(): bool
    {
        return !$this->isClosed() && !$this->goingAway && count($this->streams) < $this->peerMaxStreams && $this->nextStream <= self::MAX_WINDOW;
    }

    public function close(): void
    {
        $this->socket->close();
    }

    /**
     * @param Cancellation $until the caller's cancellation and the transfer deadline
     *
     * @throws NoResponse when the server refused the stream or went away before taking it
     * @throws TimeoutException|ParseException|StreamException
     * @throws CancelledException when `$until` comes first
     */
    public function send(Request $request, ClientLimits $limits, Cancellation $until): Response
    {
        if (!$this->hasRoom()) {
            throw new NoResponse('the HTTP/2 connection takes no more requests', true);
        }
        $stream = new H2Stream($this->nextStream, $request->getMethod() === 'HEAD', $this->peerInitialWindow, self::STREAM_WINDOW);
        $this->nextStream += 2;
        $this->streams[$stream->id] = $stream;
        $this->busy();
        $status = $this->exchange($stream, $request, $limits, $until);
        $tooLarge = null;
        $length = $stream->headers['content-length'][0] ?? null;
        if (!$stream->head && $length !== null && preg_match('/\A\d{1,18}\z/', $length) === 1 && (int) $length > $limits->responseBytes) {
            $tooLarge = "the response body size exceeded the limit of {$limits->responseBytes} bytes (content-length {$length})";
        }
        $done = false;
        $body = new ResponseBody(
            function (?Cancellation $cancellation) use ($stream, $limits, $until, &$done, $tooLarge): ?string {
                if ($done) {
                    return null;
                }
                $deadline = $cancellation === null ? $until : new CompositeCancellation($until, $cancellation);
                try {
                    if ($tooLarge !== null) {
                        throw new ParseException($tooLarge);
                    }
                    while ($stream->pieces === [] && !$stream->ended) {
                        if ($stream->error !== null) {
                            throw $stream->error;
                        }
                        $this->wait($stream, $limits, $deadline);
                    }
                    if ($stream->received > $limits->responseBytes) {
                        throw new ParseException("the response body size exceeded the limit of {$limits->responseBytes} bytes");
                    }
                } catch (\Throwable $error) {
                    $done = true;
                    $this->reset($stream, ErrorCode::CANCEL);
                    if ($error instanceof ParseException || $error instanceof TimeoutException || $error instanceof NoResponse) {
                        throw new StreamException($error->getMessage(), 0, $error);
                    }

                    throw $error;
                }
                $piece = array_shift($stream->pieces);
                if ($piece === null) {
                    $done = true;

                    return null;
                }
                $this->consumed($stream, strlen($piece));

                return $piece;
            },
            function () use ($stream, &$done): void {
                if (!$done) {
                    $done = true;
                    $this->reset($stream, ErrorCode::CANCEL); // only this stream: the connection goes on
                }
            },
        );

        return new Response('2', $status, '', $stream->headers, $body, $request);
    }

    /** Sends the request and waits for the answer's status; a failure resets the stream. */
    private function exchange(H2Stream $stream, Request $request, ClientLimits $limits, Cancellation $until): int
    {
        try {
            $this->sendRequest($stream, $request, $until);
            while (true) {
                if ($stream->status !== null) {
                    return $stream->status;
                }
                if ($stream->error !== null) {
                    throw $stream->error;
                }
                $this->wait($stream, $limits, $until);
            }
        } catch (\Throwable $error) {
            $this->reset($stream, ErrorCode::CANCEL);

            throw $error;
        }
    }

    private function sendRequest(H2Stream $stream, Request $request, Cancellation $until): void
    {
        $uri = $request->getUri();
        $headers = $request->getHeaders();
        $authority = $headers['host'][0] ?? ($uri->getHost() . ($uri->getPort() === null ? '' : ':' . $uri->getPort()));
        $fields = [
            [':method', $request->getMethod()],
            [':scheme', $uri->getScheme()],
            [':authority', $authority],
            [':path', ($uri->getPath() === '' ? '/' : $uri->getPath()) . ($uri->getQuery() === '' ? '' : '?' . $uri->getQuery())],
        ];
        $headers['user-agent'] ??= ['Raphp'];
        $headers['accept'] ??= ['*/*'];
        unset($headers['host'], $headers['connection'], $headers['keep-alive'], $headers['proxy-connection'], $headers['transfer-encoding'], $headers['upgrade'], $headers['content-length']);
        if (isset($headers['te']) && $headers['te'] !== ['trailers']) {
            unset($headers['te']); // RFC 9113 8.2.2
        }
        $body = $request->getBody();
        if (is_string($body) && ($body !== '' || in_array($request->getMethod(), ['POST', 'PUT', 'PATCH'], true))) {
            $headers['content-length'] = [(string) strlen($body)];
        }
        foreach ($headers as $name => $values) {
            foreach ($values as $value) {
                $fields[] = [$name, $value];
            }
        }
        // a cancellation while a write waits on a server that does not read ends the connection, as over HTTP/1.1
        $id = $until->subscribe(fn() => $this->socket->close());
        try {
            $this->write(FrameWriter::headers($stream->id, Hpack::encode($fields), $body === '', max(1, $this->peerMaxFrameSize)));
            if ($body === '') {
                return;
            }
            if (is_string($body)) {
                $this->sendData($stream, $body, true);

                return;
            }
            $this->sendStream($stream, $body, $until);
        } finally {
            $until->unsubscribe($id);
        }
        if ($this->done) {
            throw $stream->error ?? new NoResponse('the connection broke while the request was sent', false);
        }
    }

    private function sendStream(H2Stream $stream, ReadableStream $body, Cancellation $until): void
    {
        while (($chunk = $body->read($until)) !== null) {
            if ($chunk !== '') {
                $this->sendData($stream, $chunk, false);
            }
        }
        $this->sendData($stream, '', true);
    }

    private function sendData(H2Stream $stream, string $data, bool $end): void
    {
        $offset = 0; // an offset, not the rest cut off after every frame: that would copy a large body per frame (F118)
        do {
            while (true) {
                if ($stream->error !== null) {
                    throw $stream->error;
                }
                if ($this->done) {
                    throw new NoResponse('the connection broke while the request was sent', false);
                }
                $allowed = min($stream->sendWindow, $this->sendWindow, $this->peerMaxFrameSize);
                if ($allowed > 0 || $offset >= strlen($data)) {
                    break;
                }
                /** @var Suspension<null> $waiting */
                $waiting = EventLoop::getSuspension();
                $this->waitingForWindow[] = $waiting;
                $waiting->suspend();
            }
            $piece = substr($data, $offset, max(0, $allowed));
            $offset += strlen($piece);
            $stream->sendWindow -= strlen($piece);
            $this->sendWindow -= strlen($piece);
            $this->write(FrameWriter::frame(Frame::DATA, $end && $offset >= strlen($data) ? Frame::END_STREAM : 0, $stream->id, $piece));
        } while ($offset < strlen($data));
    }

    /**
     * Waits for something to happen on the stream, at most the inactivity timeout.
     *
     * @throws TimeoutException|CancelledException
     */
    private function wait(H2Stream $stream, ClientLimits $limits, Cancellation $until): void
    {
        $cancellation = new CompositeCancellation($until, new TimeoutCancellation($limits->inactivityTimeout));
        /** @var Suspension<null> $suspension */
        $suspension = EventLoop::getSuspension();
        $stream->waiter = $suspension;
        $id = $cancellation->subscribe(static function (CancelledException $cancelled) use ($stream, $suspension): void {
            if ($stream->waiter === $suspension) {
                $stream->waiter = null;
                $suspension->throw($cancelled);
            }
        });
        try {
            $suspension->suspend();
        } catch (CancelledException $cancelled) {
            $until->throwIfRequested();

            throw new TimeoutException("nothing came from the server for {$limits->inactivityTimeout} s (the inactivity timeout)", 0, $cancelled);
        } finally {
            $cancellation->unsubscribe($id);
        }
    }

    /** The caller read `$bytes`: given back to the server once a quarter of a window has been read. */
    private function consumed(H2Stream $stream, int $bytes): void
    {
        $stream->unacked += $bytes;
        if ($stream->unacked >= self::STREAM_WINDOW / 4 && isset($this->streams[$stream->id])) {
            $stream->receiveWindow += $stream->unacked;
            $this->write(FrameWriter::windowUpdate($stream->id, $stream->unacked));
            $stream->unacked = 0;
        }
        $this->giveBack($bytes);
    }

    /** `$bytes` more of the connection window are free: given back once a quarter of it is. */
    private function giveBack(int $bytes): void
    {
        $this->unacked += $bytes;
        if ($this->unacked >= self::CONNECTION_WINDOW / 4) {
            $this->receiveWindow += $this->unacked;
            $this->write(FrameWriter::windowUpdate(0, $this->unacked));
            $this->unacked = 0;
        }
    }

    /** Ends a stream before the caller has read it all: RST_STREAM unless the server has ended it already. */
    private function reset(H2Stream $stream, int $errorCode): void
    {
        $this->giveBack(array_sum(array_map(strlen(...), $stream->pieces))); // never to be read
        $stream->pieces = [];
        if (!isset($this->streams[$stream->id])) {
            return;
        }
        if (!$this->isClosed()) {
            $this->write(FrameWriter::rstStream($stream->id, $errorCode));
        }
        $stream->fail(new CancelledException());
        $this->forget($stream);
    }

    /** The server has sent all of the stream: it no longer counts against the streams at once. */
    private function ended(H2Stream $stream): void
    {
        $stream->ended = true;
        $this->forget($stream);
    }

    private function forget(H2Stream $stream): void
    {
        unset($this->streams[$stream->id]);
        $this->wakeSenders();
        if ($this->streams === []) {
            if ($this->goingAway) {
                $this->close();
            } else {
                $this->idle();
            }
        }
        $this->pool->streamEnded($this);
    }

    private function busy(): void
    {
        if ($this->idleTimer !== null) {
            EventLoop::cancel($this->idleTimer);
            $this->idleTimer = null;
        }
        $this->socket->reference();
    }

    private function idle(): void
    {
        if ($this->idleTimer !== null || $this->done) {
            return;
        }
        $this->socket->unreference(); // its reading fiber never keeps the program running while idle
        $this->idleTimer = EventLoop::unreference(EventLoop::delay($this->idleSeconds, function (): void {
            $this->idleTimer = null;
            if ($this->streams === []) {
                $this->goingAway = true;
                $this->write(FrameWriter::goaway(0, ErrorCode::NO_ERROR, 'idle'));
                $this->close();
            }
        }));
    }

    private function readFrames(): void
    {
        try {
            while (($chunk = $this->socket->read()) !== null) {
                foreach ($this->reader->feed($chunk) as $frame) {
                    $this->frame($frame);
                }
            }
            $this->end(null);
        } catch (Http2Error $error) {
            $this->write(FrameWriter::goaway(0, $error->errorCode, substr($error->getMessage(), 0, 200)));
            $this->end(new ParseException("the server broke HTTP/2: {$error->getMessage()}"));
        } catch (HpackException $error) {
            $this->write(FrameWriter::goaway(0, ErrorCode::COMPRESSION_ERROR, substr($error->getMessage(), 0, 200)));
            $this->end(new ParseException("the response headers could not be read (over {$this->headerBytes} bytes, or not valid HPACK): {$error->getMessage()}"));
        } catch (StreamException) {
            $this->end(null);
        }
    }

    /** The connection is over: every stream still open fails. */
    private function end(?\Throwable $error): void
    {
        $this->done = true;
        if ($this->idleTimer !== null) {
            EventLoop::cancel($this->idleTimer);
            $this->idleTimer = null;
        }
        foreach ($this->streams as $stream) {
            $stream->fail($error ?? ($stream->status === null
                ? new NoResponse('the server closed the connection without answering', false)
                : new ParseException('the connection ended in the middle of the body')));
        }
        $this->wakeSenders();
        $this->close();
    }

    /** @throws Http2Error|HpackException */
    private function frame(Frame $frame): void
    {
        if (!$this->settingsReceived && $frame->type !== Frame::SETTINGS) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'the first frame of a server is SETTINGS');
        }
        if ($this->continuing !== null && ($frame->type !== Frame::CONTINUATION || $frame->stream !== $this->continuing[0])) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'a frame inside a header block');
        }
        match ($frame->type) {
            Frame::DATA => $this->data($frame),
            Frame::HEADERS => $this->headers($frame),
            Frame::RST_STREAM => $this->rstStream($frame),
            Frame::SETTINGS => $this->settings($frame),
            Frame::PUSH_PROMISE => throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'a push, which this client turned off'),
            Frame::PING => $this->ping($frame),
            Frame::GOAWAY => $this->goaway($frame),
            Frame::WINDOW_UPDATE => $this->windowUpdate($frame),
            Frame::CONTINUATION => $this->continuation($frame),
            default => null, // PRIORITY and unknown types are ignored (RFC 9113 5.5)
        };
    }

    private function settings(Frame $frame): void
    {
        if ($frame->stream !== 0) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'SETTINGS on a stream');
        }
        if ($frame->has(Frame::ACK)) {
            return;
        }
        if (strlen($frame->payload) % 6 !== 0) {
            throw new Http2Error(ErrorCode::FRAME_SIZE_ERROR, 'a SETTINGS payload not a multiple of 6');
        }
        if (!$this->settingsReceived) {
            $this->peerMaxStreams = 100; // RFC 9113 6.5.2 has no limit by default; 100 is what it advises at least
        }
        $this->settingsReceived = true;
        foreach (str_split($frame->payload, 6) as $setting) {
            $id = (ord($setting[0]) << 8) | ord($setting[1]);
            $value = self::uint32($setting, 2);
            if ($id === FrameWriter::SETTINGS_MAX_CONCURRENT_STREAMS) {
                $this->peerMaxStreams = $value;
            } elseif ($id === FrameWriter::SETTINGS_INITIAL_WINDOW_SIZE) {
                if ($value > self::MAX_WINDOW) {
                    throw new Http2Error(ErrorCode::FLOW_CONTROL_ERROR, 'SETTINGS_INITIAL_WINDOW_SIZE over 2^31-1');
                }
                $delta = $value - $this->peerInitialWindow;
                $this->peerInitialWindow = $value;
                foreach ($this->streams as $stream) {
                    $stream->sendWindow += $delta;
                }
            } elseif ($id === FrameWriter::SETTINGS_MAX_FRAME_SIZE) {
                if ($value < 16_384 || $value > 16_777_215) {
                    throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'SETTINGS_MAX_FRAME_SIZE out of range');
                }
                $this->peerMaxFrameSize = $value;
            }
        }
        $this->write(FrameWriter::settingsAck());
        $this->wakeSenders();
        $this->pool->streamEnded($this); // there may be room for more now
    }

    private function ping(Frame $frame): void
    {
        if ($frame->stream !== 0 || strlen($frame->payload) !== 8) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'a PING on a stream or of other than 8 bytes');
        }
        if (!$frame->has(Frame::ACK)) {
            $this->write(FrameWriter::pingAck($frame->payload));
        }
    }

    private function goaway(Frame $frame): void
    {
        if ($frame->stream !== 0 || strlen($frame->payload) < 8) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'a GOAWAY on a stream or too short');
        }
        $this->goingAway = true;
        $last = self::uint32($frame->payload) & 0x7FFFFFFF;
        foreach ($this->streams as $stream) {
            if ($stream->id > $last) {
                // never taken by the server: safe to send again
                $stream->fail(new NoResponse('the server went away before taking the request', true));
                unset($this->streams[$stream->id]);
            }
        }
        if ($this->streams === []) {
            $this->close();
        }
    }

    private function rstStream(Frame $frame): void
    {
        if ($frame->stream === 0 || strlen($frame->payload) !== 4) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'an RST_STREAM on stream 0 or of other than 4 bytes');
        }
        $stream = $this->streams[$frame->stream] ?? null;
        if ($stream === null) {
            return;
        }
        $code = self::uint32($frame->payload);
        $stream->fail($code === ErrorCode::REFUSED_STREAM && $stream->status === null
                ? new NoResponse('the server refused the stream', true)
                : new ParseException(sprintf('the server reset the stream (error 0x%x)', $code)));
        $this->forget($stream);
    }

    private function windowUpdate(Frame $frame): void
    {
        if (strlen($frame->payload) !== 4) {
            throw new Http2Error(ErrorCode::FRAME_SIZE_ERROR, 'a WINDOW_UPDATE of other than 4 bytes');
        }
        $increment = self::uint32($frame->payload) & 0x7FFFFFFF;
        if ($frame->stream === 0) {
            if ($increment === 0) {
                throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'a WINDOW_UPDATE of 0');
            }
            $this->sendWindow += $increment;
            if ($this->sendWindow > self::MAX_WINDOW) {
                throw new Http2Error(ErrorCode::FLOW_CONTROL_ERROR, 'the connection window over 2^31-1');
            }
        } elseif (($stream = $this->streams[$frame->stream] ?? null) !== null) {
            $stream->sendWindow += $increment;
        }
        $this->wakeSenders();
    }

    private function data(Frame $frame): void
    {
        $length = strlen($frame->payload); // padding included: it counts against the windows
        if ($length > $this->receiveWindow) {
            throw new Http2Error(ErrorCode::FLOW_CONTROL_ERROR, 'DATA past the connection window');
        }
        $this->receiveWindow -= $length;
        $stream = $this->streams[$frame->stream] ?? null;
        if ($frame->stream === 0 || $frame->stream >= $this->nextStream) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'DATA on a stream this client did not open');
        }
        if ($stream === null || $stream->status === null) {
            $this->giveBack($length); // a stream this side has ended, or DATA before the headers: dropped
            if ($stream !== null) {
                $stream->fail(new ParseException('the server sent a body before its headers'));
                $this->forget($stream);
            }

            return;
        }
        if ($length > $stream->receiveWindow) {
            throw new Http2Error(ErrorCode::FLOW_CONTROL_ERROR, 'DATA past the stream window');
        }
        $stream->receiveWindow -= $length;
        $payload = $this->unpad($frame);
        $this->giveBack($length - strlen($payload)); // the padding is never read
        if ($payload !== '') {
            $stream->pieces[] = $payload;
            $stream->received += strlen($payload);
        }
        if ($frame->has(Frame::END_STREAM)) {
            $this->ended($stream);
        }
        $stream->wake();
    }

    private function headers(Frame $frame): void
    {
        if ($frame->stream === 0) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'HEADERS on stream 0');
        }
        $block = $this->unpad($frame);
        if ($frame->has(Frame::PRIORITY_FLAG)) {
            $block = substr($block, 5);
        }
        if (!$frame->has(Frame::END_HEADERS)) {
            $this->continuing = [$frame->stream, $frame->flags, $block];

            return;
        }
        $this->headerBlock($frame->stream, $frame->flags, $block);
    }

    private function continuation(Frame $frame): void
    {
        if ($this->continuing === null) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'CONTINUATION without a header block');
        }
        [$stream, $flags, $block] = $this->continuing;
        $block .= $frame->payload;
        if (strlen($block) > $this->headerBytes) {
            throw new HpackException("a header block over {$this->headerBytes} bytes");
        }
        if (!$frame->has(Frame::END_HEADERS)) {
            $this->continuing = [$stream, $flags, $block];

            return;
        }
        $this->continuing = null;
        $this->headerBlock($stream, $flags, $block);
    }

    /** A whole header block: an interim answer, the answer, or trailers. */
    private function headerBlock(int $id, int $flags, string $block): void
    {
        $fields = $this->hpack->decode($block); // decoded even for a stream reset here: the table must stay in step
        if ($id >= $this->nextStream || $id % 2 === 0) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'HEADERS on a stream this client did not open');
        }
        $stream = $this->streams[$id] ?? null;
        if ($stream === null) {
            return;
        }
        $endStream = ($flags & Frame::END_STREAM) !== 0;
        if ($stream->status !== null) {
            if (!$endStream) {
                $stream->fail(new ParseException('trailers that do not end the stream'));
            }
            $this->ended($stream); // trailers are not kept
            $stream->wake();

            return;
        }
        $status = null;
        $headers = [];
        foreach ($fields as [$name, $value]) {
            if ($name === ':status' && $status === null && $headers === [] && preg_match('/\A[1-9]\d\d\z/', $value) === 1) {
                $status = (int) $value;
            } elseif ($name === '' || $name[0] === ':' || $name !== strtolower($name)) {
                $stream->fail(new ParseException("the answer has a field that is not valid ({$name})"));

                return;
            } else {
                $headers[$name][] = $value;
            }
        }
        if ($status === null || $status === 101) {
            $stream->fail(new ParseException($status === null ? 'the answer has no :status' : 'the server switched protocols, which HTTP/2 does not allow'));

            return;
        }
        if ($status < 200) {
            return; // interim: the answer follows
        }
        $stream->status = $status;
        $stream->headers = $headers;
        if ($endStream || $stream->head) {
            $this->ended($stream);
        }
        $stream->wake();
    }

    private function unpad(Frame $frame): string
    {
        if (!$frame->has(Frame::PADDED)) {
            return $frame->payload;
        }
        if ($frame->payload === '' || ord($frame->payload[0]) >= strlen($frame->payload)) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'padding as long as the frame');
        }

        return substr($frame->payload, 1, strlen($frame->payload) - 1 - ord($frame->payload[0]));
    }

    private function wakeSenders(): void
    {
        $waiting = $this->waitingForWindow;
        $this->waitingForWindow = [];
        foreach ($waiting as $suspension) {
            $suspension->resume(null);
        }
    }

    private function write(string $bytes): void
    {
        if ($this->socket->isClosed()) {
            return;
        }
        try {
            $this->socket->write($bytes);
        } catch (StreamException) {
            $this->done = true;
            $this->close();
        }
    }

    /** A 32-bit number in network order. */
    private static function uint32(string $bytes, int $offset = 0): int
    {
        return (ord($bytes[$offset]) << 24) | (ord($bytes[$offset + 1]) << 16) | (ord($bytes[$offset + 2]) << 8) | ord($bytes[$offset + 3]);
    }
}
