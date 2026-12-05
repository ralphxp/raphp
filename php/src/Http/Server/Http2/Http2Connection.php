<?php

declare(strict_types=1);

namespace Raphp\Http\Server\Http2;

use Closure;
use Psr\Log\LoggerInterface;

use function Raphp\Async\async;

use Raphp\Async\CancelledException;
use Raphp\Async\TimeoutCancellation;
use Raphp\Http\Server\Client;
use Raphp\Http\Server\ClientException;
use Raphp\Http\Server\Http1\Writer;
use Raphp\Http\Server\Http2\Internal\Body;
use Raphp\Http\Server\Http2\Internal\Stream;
use Raphp\Http\Server\HttpErrorException;
use Raphp\Http\Server\Internal\RequestUri;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestBody;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;
use Raphp\Socket\Socket;
use Raphp\Stream\ReadableBuffer;
use Raphp\Stream\StreamException;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;

/**
 * One HTTP/2 connection (RFC 9113, plan P10.6c): the preface and settings, streams each answered in a fiber of its
 * own, flow control both ways, priorities ignored (9113 5.3.2), no server push.
 *
 * Limits against the known attacks: at most {@see self::MAX_STREAMS} streams at once (more are refused with
 * REFUSED_STREAM); a header block, CONTINUATION frames included, bounded by the head limit (ENHANCE_YOUR_CALM); a
 * client that resets streams faster than {@see self::MAX_RESETS} in {@see self::RESET_WINDOW} seconds ("rapid reset",
 * CVE-2023-44487), or floods PING or SETTINGS, is sent GOAWAY with ENHANCE_YOUR_CALM; window overflows are flow-control
 * errors; a request body is never held past the window this side gives.
 *
 * @internal
 */
final class Http2Connection
{
    public const string PREFACE = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n";

    public const int MAX_STREAMS = 100;

    public const int MAX_RESETS = 200;

    public const float RESET_WINDOW = 10.0;

    /** PING and SETTINGS frames a second before it is a flood. */
    private const int MAX_CONTROL = 200;

    private const int WINDOW = 65_535;

    private const int MAX_WINDOW = 0x7FFFFFFF;

    private readonly FrameReader $reader;

    private readonly Hpack $hpack;

    /** @var array<int, Stream> open streams by id */
    private array $streams = [];

    /** @var array<int, true> streams recently closed, so late frames on them are told from frames on idle ones */
    private array $closed = [];

    private int $lastStream = 0;

    private bool $settingsReceived = false;

    /** @var ?array{int, int, string} the header block being received, across CONTINUATION frames: [stream, flags, block] */
    private ?array $continuing = null;

    private int $peerMaxFrameSize = 16_384;

    private int $peerInitialWindow = self::WINDOW;

    /** Bytes this side may still send on the connection. */
    private int $sendWindow = self::WINDOW;

    /** Bytes the peer may still send on the connection. */
    private int $receiveWindow = self::WINDOW;

    /** @var list<Suspension<null>> senders waiting for window */
    private array $waitingForWindow = [];

    /** @var list<float> when the client's recent resets came (hrtime seconds) */
    private array $resets = [];

    /** @var array{int, int} the second and how many PING and SETTINGS came in it */
    private array $control = [0, 0];

    private bool $goingAway = false;

    private bool $done = false;

    /** When a frame last came or a stream was last answered (hrtime), for the idle timeout. */
    private int $lastActive = 0;

    /**
     * @param Closure(int, ?string): Response $errorPage
     * @param Closure(): void $acquire
     * @param Closure(): void $release
     */
    public function __construct(
        private readonly Socket $socket,
        private readonly Client $client,
        private readonly bool $tls,
        private readonly RequestHandler $handler,
        private readonly Closure $errorPage,
        private readonly LoggerInterface $logger,
        private readonly int $headerBytes,
        private readonly int $bodyBytes,
        private readonly float $streamTimeout,
        private readonly float $connectionTimeout,
        private readonly Closure $acquire,
        private readonly Closure $release,
    ) {
        $this->reader = new FrameReader();
        $this->hpack = new Hpack(4096, $headerBytes);
    }

    /** Serves the connection; `$read` holds the bytes already read (the preface, or part of it). */
    public function run(string $read): void
    {
        try {
            while (strlen($read) < strlen(self::PREFACE)) {
                $bytes = $this->socket->read(new TimeoutCancellation($this->streamTimeout));
                if ($bytes === null) {
                    return;
                }
                $read .= $bytes;
            }
            if (!str_starts_with($read, self::PREFACE)) {
                $this->write(FrameWriter::goaway(0, ErrorCode::PROTOCOL_ERROR, 'no HTTP/2 preface'));

                return;
            }
            $this->write(FrameWriter::settings([
                FrameWriter::SETTINGS_MAX_CONCURRENT_STREAMS => self::MAX_STREAMS,
                FrameWriter::SETTINGS_INITIAL_WINDOW_SIZE => self::WINDOW,
                FrameWriter::SETTINGS_MAX_FRAME_SIZE => 16_384,
                FrameWriter::SETTINGS_MAX_HEADER_LIST_SIZE => $this->headerBytes,
            ]));
            $bytes = substr($read, strlen(self::PREFACE));
            while (!$this->done) {
                if ($bytes !== '') {
                    foreach ($this->reader->feed($bytes) as $frame) {
                        $this->frame($frame);
                        if ($this->done) {
                            break;
                        }
                    }
                }
                if ($this->done || ($this->goingAway && !$this->busy())) {
                    break;
                }
                try {
                    $bytes = $this->socket->read(new TimeoutCancellation($this->connectionTimeout));
                } catch (CancelledException) {
                    // idle: nothing came for connectionTimeout, and no stream has been waiting for its response since
                    // (a read begun while a request was answered must not keep the connection for longer)
                    if ($this->busy() || hrtime(true) - $this->lastActive < (int) ($this->connectionTimeout * 1e9)) {
                        $bytes = '';

                        continue;
                    }
                    $this->write(FrameWriter::goaway($this->lastStream, ErrorCode::NO_ERROR, 'idle'));

                    return;
                }
                if ($bytes === null) {
                    return;
                }
                $this->lastActive = hrtime(true);
            }
        } catch (Http2Error $error) {
            $this->write(FrameWriter::goaway($this->lastStream, $error->errorCode, substr($error->getMessage(), 0, 200)));
        } catch (HpackException $error) {
            $this->write(FrameWriter::goaway($this->lastStream, ErrorCode::COMPRESSION_ERROR, substr($error->getMessage(), 0, 200)));
        } catch (StreamException) {
            // the client went away
        } finally {
            $this->done = true;
            foreach ($this->streams as $stream) {
                $stream->cancel->cancel();
                $stream->body?->fail(new ClientException($this->client, 'the connection ended', 400));
            }
            $this->wakeSenders();
            $this->socket->close();
        }
    }

    /** Stops taking new streams; the open ones are answered, then the connection closes. */
    public function stop(): void
    {
        if (!$this->goingAway && !$this->done) {
            $this->goingAway = true;
            async(fn() => $this->write(FrameWriter::goaway($this->lastStream, ErrorCode::NO_ERROR, 'the server is stopping')))->ignore();
        }
        if (!$this->busy()) {
            $this->socket->close();
        }
    }

    public function isBusy(): bool
    {
        return $this->streams !== [];
    }

    /** @throws Http2Error|HpackException */
    private function frame(Frame $frame): void
    {
        if (!$this->settingsReceived && $frame->type !== Frame::SETTINGS) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'the first frame of a client is SETTINGS');
        }
        if ($this->continuing !== null && ($frame->type !== Frame::CONTINUATION || $frame->stream !== $this->continuing[0])) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'a frame inside a header block');
        }
        match ($frame->type) {
            Frame::DATA => $this->data($frame),
            Frame::HEADERS => $this->headers($frame),
            Frame::PRIORITY => $this->priority($frame),
            Frame::RST_STREAM => $this->rstStream($frame),
            Frame::SETTINGS => $this->settings($frame),
            Frame::PUSH_PROMISE => throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'a client does not push'),
            Frame::PING => $this->ping($frame),
            Frame::GOAWAY => $this->goaway($frame),
            Frame::WINDOW_UPDATE => $this->windowUpdate($frame),
            Frame::CONTINUATION => $this->continuation($frame),
            default => null, // an unknown type is ignored (RFC 9113 5.5)
        };
    }

    private function settings(Frame $frame): void
    {
        if ($frame->stream !== 0) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'SETTINGS on a stream');
        }
        if ($frame->has(Frame::ACK)) {
            if ($frame->payload !== '') {
                throw new Http2Error(ErrorCode::FRAME_SIZE_ERROR, 'a SETTINGS ack with a payload');
            }

            return;
        }
        if (strlen($frame->payload) % 6 !== 0) {
            throw new Http2Error(ErrorCode::FRAME_SIZE_ERROR, 'a SETTINGS payload not a multiple of 6');
        }
        $this->flood();
        $this->settingsReceived = true;
        foreach (str_split($frame->payload, 6) as $setting) {
            $id = (ord($setting[0]) << 8) | ord($setting[1]);
            $value = self::uint32($setting, 2);
            if ($id === FrameWriter::SETTINGS_ENABLE_PUSH && $value > 1) {
                throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'SETTINGS_ENABLE_PUSH is 0 or 1');
            }
            if ($id === FrameWriter::SETTINGS_INITIAL_WINDOW_SIZE) {
                if ($value > self::MAX_WINDOW) {
                    throw new Http2Error(ErrorCode::FLOW_CONTROL_ERROR, 'SETTINGS_INITIAL_WINDOW_SIZE over 2^31-1');
                }
                $delta = $value - $this->peerInitialWindow;
                $this->peerInitialWindow = $value;
                foreach ($this->streams as $stream) {
                    $stream->sendWindow += $delta;
                    if ($stream->sendWindow > self::MAX_WINDOW) {
                        throw new Http2Error(ErrorCode::FLOW_CONTROL_ERROR, 'a stream window over 2^31-1');
                    }
                }
                $this->wakeSenders();
            }
            if ($id === FrameWriter::SETTINGS_MAX_FRAME_SIZE) {
                if ($value < 16_384 || $value > 16_777_215) {
                    throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'SETTINGS_MAX_FRAME_SIZE out of range');
                }
                $this->peerMaxFrameSize = $value;
            }
        }
        $this->write(FrameWriter::settingsAck());
    }

    private function ping(Frame $frame): void
    {
        if ($frame->stream !== 0) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'PING on a stream');
        }
        if (strlen($frame->payload) !== 8) {
            throw new Http2Error(ErrorCode::FRAME_SIZE_ERROR, 'a PING of other than 8 bytes');
        }
        if (!$frame->has(Frame::ACK)) {
            $this->flood();
            $this->write(FrameWriter::pingAck($frame->payload));
        }
    }

    private function goaway(Frame $frame): void
    {
        if ($frame->stream !== 0) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'GOAWAY on a stream');
        }
        $this->goingAway = true; // no new stream; the open ones are answered
    }

    private function priority(Frame $frame): void
    {
        if ($frame->stream === 0) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'PRIORITY on stream 0');
        }
        if (strlen($frame->payload) !== 5) {
            $this->resetStream($frame->stream, ErrorCode::FRAME_SIZE_ERROR);

            return;
        }
        if ((self::uint32($frame->payload) & 0x7FFFFFFF) === $frame->stream) {
            $this->resetStream($frame->stream, ErrorCode::PROTOCOL_ERROR); // a stream that depends on itself
        }
    }

    private function rstStream(Frame $frame): void
    {
        if ($frame->stream === 0) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'RST_STREAM on stream 0');
        }
        if (strlen($frame->payload) !== 4) {
            throw new Http2Error(ErrorCode::FRAME_SIZE_ERROR, 'an RST_STREAM of other than 4 bytes');
        }
        if ($frame->stream > $this->lastStream) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'RST_STREAM on an idle stream');
        }
        $now = hrtime(true) / 1e9;
        $this->resets[] = $now;
        while ($this->resets !== [] && $this->resets[0] < $now - self::RESET_WINDOW) {
            array_shift($this->resets);
        }
        if (count($this->resets) > self::MAX_RESETS) {
            throw new Http2Error(ErrorCode::ENHANCE_YOUR_CALM, 'streams reset too fast');
        }
        $stream = $this->streams[$frame->stream] ?? null;
        if ($stream !== null) {
            $stream->cancel->cancel();
            $stream->body?->fail(new ClientException($this->client, 'the client cancelled the request', 400));
            $this->close($stream);
        }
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
            $this->wakeSenders();

            return;
        }
        if ($frame->stream > $this->lastStream) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'WINDOW_UPDATE on an idle stream');
        }
        $stream = $this->streams[$frame->stream] ?? null;
        if ($stream === null) {
            return; // closed: ignored
        }
        if ($increment === 0) {
            $this->resetStream($stream->id, ErrorCode::PROTOCOL_ERROR);

            return;
        }
        $stream->sendWindow += $increment;
        if ($stream->sendWindow > self::MAX_WINDOW) {
            $this->resetStream($stream->id, ErrorCode::FLOW_CONTROL_ERROR);

            return;
        }
        $this->wakeSenders();
    }

    private function data(Frame $frame): void
    {
        if ($frame->stream === 0) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'DATA on stream 0');
        }
        $payload = $this->unpad($frame);
        $length = strlen($frame->payload); // the whole frame counts against the windows, padding included
        if ($length > $this->receiveWindow) {
            throw new Http2Error(ErrorCode::FLOW_CONTROL_ERROR, 'DATA past the connection window');
        }
        $this->receiveWindow -= $length;
        $stream = $this->streams[$frame->stream] ?? null;
        if ($stream !== null && $stream->answered) {
            $this->giveBack(0, $length);
            if ($length > 0) {
                $this->resetStream($stream->id, ErrorCode::NO_ERROR); // answered already: the rest is not wanted
            } elseif ($frame->has(Frame::END_STREAM)) {
                $this->endOfRequest($stream); // the client ends it: closed quietly
            }

            return;
        }
        if ($stream === null || !$stream->remoteOpen) {
            $this->giveBack(0, $length);
            if ($frame->stream > $this->lastStream) {
                throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'DATA on an idle stream');
            }
            if ($stream !== null || isset($this->closed[$frame->stream])) {
                $this->resetStream($frame->stream, ErrorCode::STREAM_CLOSED);

                return;
            }
            throw new Http2Error(ErrorCode::STREAM_CLOSED, 'DATA on a closed stream');
        }
        if ($length > $stream->receiveWindow) {
            $this->resetStream($stream->id, ErrorCode::FLOW_CONTROL_ERROR);

            return;
        }
        $stream->receiveWindow -= $length;
        if ($stream->overLimit) {
            $this->giveBack($stream->id, $length); // dropped: the 413 is on its way

            return;
        }
        $stream->received += strlen($payload);
        if ($length > strlen($payload)) {
            $this->giveBack($stream->id, $length - strlen($payload)); // the padding is never read
        }
        if ($stream->received > $this->bodyBytes) {
            $stream->body?->fail(new ClientException($this->client, "the request body is over its limit of {$this->bodyBytes} bytes", 413));
            $stream->overLimit = true;
            $this->giveBack($stream->id, $length);

            return;
        }
        if ($payload !== '') {
            $stream->body?->push($payload);
        }
        if ($frame->has(Frame::END_STREAM)) {
            $this->endOfRequest($stream);
        }
    }

    private function headers(Frame $frame): void
    {
        if ($frame->stream === 0) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'HEADERS on stream 0');
        }
        $block = $this->unpad($frame);
        if ($frame->has(Frame::PRIORITY_FLAG)) {
            if (strlen($block) < 5) {
                throw new Http2Error(ErrorCode::FRAME_SIZE_ERROR, 'HEADERS too short for its priority');
            }
            if ((self::uint32($block) & 0x7FFFFFFF) === $frame->stream) {
                $this->resetStream($frame->stream, ErrorCode::PROTOCOL_ERROR);

                return;
            }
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
            throw new Http2Error(ErrorCode::ENHANCE_YOUR_CALM, 'a header block over its limit (CONTINUATION flood)');
        }
        if (!$frame->has(Frame::END_HEADERS)) {
            $this->continuing = [$stream, $flags, $block];

            return;
        }
        $this->continuing = null;
        $this->headerBlock($stream, $flags, $block);
    }

    /** A whole header block: a new request, or trailers. */
    private function headerBlock(int $id, int $flags, string $block): void
    {
        $fields = $this->hpack->decode($block); // decoded even for a stream refused below: the table must stay in step
        $existing = $this->streams[$id] ?? null;
        if ($existing !== null) {
            // trailers: must end the stream; they are not kept
            if (!$existing->remoteOpen) {
                $this->resetStream($id, ErrorCode::STREAM_CLOSED);

                return;
            }
            if (($flags & Frame::END_STREAM) === 0) {
                $this->resetStream($id, ErrorCode::PROTOCOL_ERROR);

                return;
            }
            $this->endOfRequest($existing);

            return;
        }
        if ($id % 2 === 0 || $id <= $this->lastStream) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'a new stream with an even or used id');
        }
        $this->lastStream = $id;
        if ($this->goingAway) {
            $this->resetStream($id, ErrorCode::REFUSED_STREAM);

            return;
        }
        if (count($this->streams) >= self::MAX_STREAMS) {
            $this->resetStream($id, ErrorCode::REFUSED_STREAM);

            return;
        }
        $request = $this->request($fields);
        if ($request === null) {
            $this->resetStream($id, ErrorCode::PROTOCOL_ERROR);

            return;
        }
        $stream = new Stream($id, self::WINDOW, $this->peerInitialWindow);
        $length = $request->getHeader('content-length');
        $stream->contentLength = $length === null ? null : (int) $length;
        $this->streams[$id] = $stream;
        $body = new Body(fn(int $read) => $this->giveBack($id, $read));
        $stream->body = $body;
        $request->setBody(new RequestBody($body));
        if (($flags & Frame::END_STREAM) !== 0) {
            $this->endOfRequest($stream);
        }
        async(fn() => $this->respond($stream, $request))->ignore();
    }

    /**
     * The request of a header block, or null when it is malformed (RFC 9113 8.1.1, 8.3).
     *
     * @param list<array{string, string}> $fields
     */
    private function request(array $fields): ?Request
    {
        $pseudo = [];
        $headers = [];
        $regular = false;
        foreach ($fields as [$name, $value]) {
            if (strtolower($name) !== $name || str_contains($value, "\0") || str_contains($value, "\r") || str_contains($value, "\n")) {
                return null;
            }
            if (str_starts_with($name, ':')) {
                if ($regular || isset($pseudo[$name]) || !in_array($name, [':method', ':scheme', ':path', ':authority'], true)) {
                    return null;
                }
                $pseudo[$name] = $value;

                continue;
            }
            $regular = true;
            if (in_array($name, ['connection', 'keep-alive', 'proxy-connection', 'transfer-encoding', 'upgrade'], true) || ($name === 'te' && $value !== 'trailers')) {
                return null;
            }
            if ($name === 'content-length' && preg_match('/\A\d{1,18}\z/', $value) !== 1) {
                return null;
            }
            $headers[$name][] = $value;
        }
        $method = $pseudo[':method'] ?? '';
        $path = $pseudo[':path'] ?? '';
        if ($method === '' || !isset($pseudo[':scheme']) || $path === '' || $method === 'CONNECT' || !str_starts_with($path, '/')) {
            return null;
        }
        if (isset($headers['cookie'])) {
            $headers['cookie'] = [implode('; ', $headers['cookie'])]; // split for compression; joined again (8.2.3)
        }
        $host = $pseudo[':authority'] ?? ($headers['host'][0] ?? '');
        $uri = RequestUri::fromTarget($this->tls ? 'https' : 'http', $host, $path);
        if ($uri === null) {
            return null;
        }
        try {
            $request = new Request($this->client, $method, $uri, [], '', '2');
        } catch (\InvalidArgumentException) {
            return null;
        }
        $request->setCheckedHeaders($headers);

        return $request;
    }

    private function endOfRequest(Stream $stream): void
    {
        $stream->remoteOpen = false;
        if ($stream->contentLength !== null && $stream->contentLength !== $stream->received) {
            $stream->body?->fail(new ClientException($this->client, 'content-length and the data sent differ', 400));
            $this->resetStream($stream->id, ErrorCode::PROTOCOL_ERROR);

            return;
        }
        $stream->body?->end();
        if ($stream->answered) {
            $this->close($stream);
        }
    }

    /** True while a stream waits for its response (not one answered that only waits for the peer to end it). */
    private function busy(): bool
    {
        foreach ($this->streams as $stream) {
            if (!$stream->answered) {
                return true;
            }
        }

        return false;
    }

    private function respond(Stream $stream, Request $request): void
    {
        ($this->acquire)();
        try {
            try {
                $response = $this->handler->handleRequest($request);
            } catch (HttpErrorException $error) {
                $response = ($this->errorPage)($error->getStatus(), $error->getReason());
            } catch (ClientException $error) {
                $response = ($this->errorPage)($error->getStatus(), null);
            } catch (\Throwable $error) {
                $this->logger->error('a request handler failed: ' . $error->getMessage(), ['exception' => $error]);
                $response = ($this->errorPage)(500, null);
            }
        } finally {
            ($this->release)();
        }
        if (!isset($this->streams[$stream->id]) || $this->done) {
            $response->getBody()->close(); // reset by the client meanwhile

            return;
        }
        try {
            $this->send($stream, $request, $response);
        } catch (StreamException|CancelledException) {
            // the client reset the stream, or went away
        } catch (\Throwable $error) {
            $this->logger->error('a response body failed while it was sent: ' . $error->getMessage(), ['exception' => $error]);
            $this->resetStream($stream->id, ErrorCode::INTERNAL_ERROR);
        } finally {
            $this->lastActive = hrtime(true);
            if ($stream->remoteOpen && isset($this->streams[$stream->id])) {
                // answered before the whole request came: the rest of its body is not wanted (RFC 9113 8.1). The
                // stream is kept, so the peer's frames on it are still checked, until it ends it, resets it or sends
                // more DATA (refused then with NO_ERROR); stopping does not wait for it
                $stream->body?->close();
                $stream->answered = true;
                if ($this->goingAway) {
                    $this->resetStream($stream->id, ErrorCode::NO_ERROR);
                }
            } else {
                $this->close($stream);
            }
            if ($this->goingAway && !$this->busy()) {
                $this->socket->close();
            }
        }
    }

    private function send(Stream $stream, Request $request, Response $response): void
    {
        $status = $response->getStatus();
        if ($status < 200 || $response->getUpgradeHandler() !== null) {
            $response = ($this->errorPage)(501, 'an upgrade is not available over HTTP/2');
            $status = 501;
        }
        $fields = [[':status', (string) $status]];
        foreach ($response->getHeaders() as $name => $values) {
            if (in_array($name, ['connection', 'keep-alive', 'proxy-connection', 'transfer-encoding', 'upgrade'], true)) {
                continue;
            }
            foreach ($values as $value) {
                $fields[] = [$name, $value];
            }
        }
        foreach ($response->getCookies() as $cookie) {
            $fields[] = ['set-cookie', $cookie->toString()];
        }
        if (!$response->hasHeader('date')) {
            $fields[] = ['date', Writer::date(time())];
        }
        $body = $response->getBody();
        if ($request->getMethod() === 'HEAD' || !Writer::mayHaveBody($status)) {
            $body->close();
            $this->write(FrameWriter::headers($stream->id, Hpack::encode($fields), true, max(1, $this->peerMaxFrameSize)));

            return;
        }
        $this->write(FrameWriter::headers($stream->id, Hpack::encode($fields), false, max(1, $this->peerMaxFrameSize)));
        // what is sent is followed by an offset into `$pending`: cutting the rest off after every frame would copy a
        // large body once per frame (F118: 20 MiB took 12 s)
        $pending = '';
        $offset = 0;
        while (true) {
            $chunk = $body->read($stream->cancel->getCancellation());
            if ($chunk === null) {
                break;
            }
            // each piece is sent as it comes, not held until a frame is full: a stream that waits between its
            // pieces would otherwise reach the client only at its end (F120)
            $pending = ($offset === 0 ? $pending : substr($pending, $offset)) . $chunk;
            $offset = 0;
            if ($body instanceof ReadableBuffer) {
                continue; // whole already: sent below, its last frame ending the stream
            }
            while ($offset < strlen($pending)) {
                $offset = $this->sendData($stream, $pending, $offset, false);
            }
        }
        do {
            $offset = $this->sendData($stream, $pending, $offset, true);
        } while ($offset < strlen($pending));
    }

    /**
     * Sends one frame of the data from `$offset`, as much as the windows allow (waiting for window as needed);
     * returns the offset of what is left.
     */
    private function sendData(Stream $stream, string $data, int $offset, bool $end): int
    {
        while (true) {
            if (!isset($this->streams[$stream->id]) || $this->done) {
                throw new CancelledException();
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

        return $offset;
    }

    /** Gives read bytes back to the windows: the connection's, and the stream's while it may still send. */
    private function giveBack(int $id, int $bytes): void
    {
        if ($bytes <= 0 || $this->done) {
            return;
        }
        $this->receiveWindow += $bytes;
        $frames = FrameWriter::windowUpdate(0, $bytes);
        $stream = $this->streams[$id] ?? null;
        if ($stream !== null && $stream->remoteOpen) {
            $stream->receiveWindow += $bytes;
            $frames .= FrameWriter::windowUpdate($id, $bytes);
        }
        async(fn() => $this->write($frames))->ignore();
    }

    private function resetStream(int $id, int $errorCode): void
    {
        $this->write(FrameWriter::rstStream($id, $errorCode));
        $stream = $this->streams[$id] ?? null;
        if ($stream !== null) {
            $stream->cancel->cancel();
            $this->close($stream);
        } else {
            $this->closed[$id] = true;
        }
    }

    private function close(Stream $stream): void
    {
        unset($this->streams[$stream->id]);
        $this->closed[$stream->id] = true;
        if (count($this->closed) > 1000) {
            unset($this->closed[array_key_first($this->closed)]);
        }
        $this->wakeSenders();
    }

    private function unpad(Frame $frame): string
    {
        if (!$frame->has(Frame::PADDED)) {
            return $frame->payload;
        }
        if ($frame->payload === '') {
            throw new Http2Error(ErrorCode::FRAME_SIZE_ERROR, 'a padded frame without its pad length');
        }
        $pad = ord($frame->payload[0]);
        if ($pad >= strlen($frame->payload)) {
            throw new Http2Error(ErrorCode::PROTOCOL_ERROR, 'padding as long as the frame');
        }

        return substr($frame->payload, 1, strlen($frame->payload) - 1 - $pad);
    }

    /** A 32-bit number in network order. */
    private static function uint32(string $bytes, int $offset = 0): int
    {
        return (ord($bytes[$offset]) << 24) | (ord($bytes[$offset + 1]) << 16) | (ord($bytes[$offset + 2]) << 8) | ord($bytes[$offset + 3]);
    }

    /** Counts PING and SETTINGS; too many in a second is a flood. */
    private function flood(): void
    {
        $second = (int) (hrtime(true) / 1e9);
        $this->control = $this->control[0] === $second ? [$second, $this->control[1] + 1] : [$second, 1];
        if ($this->control[1] > self::MAX_CONTROL) {
            throw new Http2Error(ErrorCode::ENHANCE_YOUR_CALM, 'too many PING or SETTINGS frames');
        }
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
        $socket = $this->socket;
        $watchdog = EventLoop::delay($this->streamTimeout, static fn() => $socket->close());
        try {
            $socket->write($bytes);
        } catch (StreamException) {
            $this->done = true;
        } finally {
            EventLoop::cancel($watchdog);
        }
    }
}
