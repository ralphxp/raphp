<?php

declare(strict_types=1);

namespace Raphp\Tests\Http\Client;

use Closure;

use function Raphp\Async\async;
use function Raphp\Async\await;

use Raphp\Async\CancelledException;

use function Raphp\Async\delay;

use Raphp\Async\NullCancellation;
use Raphp\Async\TimeoutCancellation;
use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\NullHandler;
use Raphp\Http\Client\Internal\ConnectionPool;
use Raphp\Http\Client\Internal\Http2Connection;
use Raphp\Http\Client\Request;
use Raphp\Http\ClientLimits;
use Raphp\Http\HttpClient;
use Raphp\Http\HttpClientException;
use Raphp\Http\HttpServer;
use Raphp\Http\Router;
use Raphp\Http\Server\Http2\ErrorCode;
use Raphp\Http\Server\Http2\Frame;
use Raphp\Http\Server\Http2\FrameReader;
use Raphp\Http\Server\Http2\FrameWriter;
use Raphp\Http\Server\Http2\Hpack;
use Raphp\Http\Server\Middleware;
use Raphp\Http\Server\Request as ServerRequest;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response as ServerResponse;
use Raphp\Http\Uri;
use Raphp\Network\SelfSignedCertificate;
use Raphp\Network\SocketNetwork;
use Raphp\Network\Tls;
use Raphp\Socket\ServerSocket;
use Raphp\Socket\Socket;
use Raphp\Stream\ReadableIterableStream;
use Raphp\Stream\StreamException;
use Raphp\Tests\Support\AsyncTestCase;
use Revolt\EventLoop;

/**
 * The client over HTTP/2 (plan P10.9b): against Raphp's own server over TLS (agreed by ALPN), and against a scripted
 * server for what Raphp's server never does (refusing a stream, going away, resetting, pushing, interim answers).
 */
final class HttpClientHttp2Test extends AsyncTestCase
{
    private string $directory = '';

    private ?HttpServer $server = null;

    private ?ServerSocket $raw = null;

    private string $base = '';

    private ?HttpClient $client = null;

    /** @var array<int, int> requests per server connection id */
    private array $connections = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/raphp-h2c-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o700);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->raw?->close();
        $files = glob($this->directory . '/*');
        foreach ($files === false ? [] : $files as $file) {
            unlink($file);
        }
        rmdir($this->directory);
        self::assertSame([], $this->loopErrors);
        parent::tearDown();
    }

    public function testRequestsAtOnceShareOneHttp2Connection(): void
    {
        $this->start();
        $client = $this->client();

        $responses = await(array_map(fn(int $i) => async(fn() => $client->request(new Request("{$this->base}/hello?n={$i}"))), range(1, 50)));
        foreach ($responses as $response) {
            self::assertSame(['2', 200, 'hello'], [$response->getProtocolVersion(), $response->getStatus(), $response->getBody()->buffer()]);
        }
        self::assertCount(1, $this->connections, 'one connection: ' . json_encode($this->connections));
        self::assertSame(50, array_sum($this->connections));
    }

    public function testBodiesLargerThanTheWindowsGoBothWays(): void
    {
        $this->start();
        $client = $this->client();

        self::assertSame(4 * 1024 * 1024, strlen($client->request(new Request("{$this->base}/sized/" . (4 * 1024 * 1024)))->getBody()->buffer()));
        $big = str_repeat('u', 512 * 1024 + 7);
        self::assertSame('POST 524295', $client->request(new Request("{$this->base}/echo", 'POST', $big))->getBody()->buffer());
        $stream = new ReadableIterableStream(array_fill(0, 40, str_repeat('s', 10_000)));
        self::assertSame('POST 400000', $client->request(new Request("{$this->base}/echo", 'POST', $stream))->getBody()->buffer());
        self::assertSame('HEAD', $client->request(new Request("{$this->base}/echo", 'HEAD'))->getHeader('x-method'));
        self::assertCount(1, $this->connections);
    }

    public function testADroppedBodyOrACancelledRequestEndsOnlyItsStream(): void
    {
        $this->start();
        $client = $this->client();

        $response = $client->request(new Request("{$this->base}/sized/" . (8 * 1024 * 1024)));
        self::assertNotNull($response->getBody()->read());
        unset($response);
        try {
            $client->request(new Request("{$this->base}/slow"), new TimeoutCancellation(0.1));
            self::fail('a slow request answered at once');
        } catch (CancelledException) {
        }
        self::assertSame('hello', $client->request(new Request("{$this->base}/hello"))->getBody()->buffer());
        self::assertCount(1, $this->connections, 'the connection lives on');
    }

    public function testTheResponseLimitHoldsOverHttp2(): void
    {
        $this->start();
        $client = new HttpClient(new ClientLimits(responseBytes: 100_000), Tls::client($this->directory . '/cert.pem'));

        foreach (['/declared/200000' => '(content-length 200000)', '/streamed' => 'limit of 100000 bytes'] as $path => $expected) {
            $response = $client->request(new Request($this->base . $path));
            try {
                $response->getBody()->buffer();
                self::fail("{$path} was read whole");
            } catch (StreamException $error) {
                self::assertStringContainsString($expected, $error->getMessage(), $path);
            }
        }
        self::assertSame('hello', $client->request(new Request("{$this->base}/hello"))->getBody()->buffer());
    }

    public function testRedirectsAreFollowedOverHttp2(): void
    {
        $this->start();

        $response = $this->client()->request(new Request("{$this->base}/to-hello"));
        self::assertSame([200, 'hello', 302], [$response->getStatus(), $response->getBody()->buffer(), $response->getPreviousResponse()?->getStatus()]);
    }

    public function testAnIdleConnectionClosesWithoutKeepingTheProgramRunning(): void
    {
        $this->start();
        $pool = new ConnectionPool(1, new SocketNetwork(), Tls::client($this->directory . '/cert.pem')->withApplicationLayerProtocols(['h2']), idleSeconds: 0.1);
        $connection = $pool->acquire(Uri::parse("{$this->base}/hello"), new ClientLimits(), new NullCancellation());
        self::assertInstanceOf(Http2Connection::class, $connection);

        self::assertSame('hello', $connection->send(new Request("{$this->base}/hello"), new ClientLimits(), new NullCancellation())->getBody()->buffer());
        self::assertFalse($connection->isClosed());
        delay(0.3);
        self::assertTrue($connection->isClosed());
    }

    public function testARefusedStreamOrAGoawayIsSentAgainOnANewConnection(): void
    {
        $url = $this->script(static function (int $connection, int $stream, Closure $send): void {
            if ($stream === 3 && $connection === 1) {
                $send(FrameWriter::goaway(1, ErrorCode::NO_ERROR)); // stream 3 never taken
            } elseif ($stream === 3 && $connection === 2) {
                $send(FrameWriter::rstStream($stream, ErrorCode::REFUSED_STREAM));
            } else {
                $send(FrameWriter::headers($stream, Hpack::encode([[':status', '200']]), false, 16_384) . FrameWriter::data($stream, "c{$connection}s{$stream}", true, 16_384));
            }
        });
        $client = $this->client();

        self::assertSame('c1s1', $client->request(new Request("{$url}/"))->getBody()->buffer());
        self::assertSame('c2s1', $client->request(new Request("{$url}/"))->getBody()->buffer(), 'gone away: sent again');
        self::assertSame('c3s1', $client->request(new Request("{$url}/"))->getBody()->buffer(), 'refused: sent again');
    }

    public function testAResetOrABrokenServerFailsTheRequest(): void
    {
        $url = $this->script(static function (int $connection, int $stream, Closure $send, string $path): void {
            match ($path) {
                '/reset' => $send(FrameWriter::rstStream($stream, ErrorCode::INTERNAL_ERROR)),
                '/push' => $send(FrameWriter::frame(Frame::PUSH_PROMISE, Frame::END_HEADERS, $stream, pack('N', 2) . Hpack::encode([[':method', 'GET']]))),
                '/interim' => $send(FrameWriter::headers($stream, Hpack::encode([[':status', '103'], ['link', '</a>']]), false, 16_384)
                    . FrameWriter::headers($stream, Hpack::encode([[':status', '204'], ['x-a', '1']]), false, 16_384)
                    . FrameWriter::headers($stream, Hpack::encode([['x-trailer', '1']]), true, 16_384)),
                '/switch' => $send(FrameWriter::headers($stream, Hpack::encode([[':status', '101']]), true, 16_384)),
                '/upper' => $send(FrameWriter::headers($stream, Hpack::encode([[':status', '200'], ['X-Upper', '1']]), true, 16_384)),
                default => $send(FrameWriter::headers($stream, Hpack::encode([[':status', '200']]), true, 16_384)),
            };
        });
        $client = $this->client();

        $this->failsWith(static fn() => $client->request(new Request("{$url}/reset")), 'reset the stream (error 0x2)');
        $interim = $client->request(new Request("{$url}/interim"));
        self::assertSame([204, '1', ''], [$interim->getStatus(), $interim->getHeader('x-a'), $interim->getBody()->buffer()]);
        $this->failsWith(static fn() => $client->request(new Request("{$url}/switch")), 'switched protocols');
        $this->failsWith(static fn() => $client->request(new Request("{$url}/upper")), 'not valid (X-Upper)');
        $this->failsWith(static fn() => $client->request(new Request("{$url}/push")), 'a push');
    }

    public function testTheServersStreamLimitAndWindowsAreKept(): void
    {
        $open = [];
        $most = 0;
        $granted = [0 => 65_535];
        $received = [0 => 0];
        $overrun = [];
        $url = $this->script(
            static function (int $connection, int $stream, Closure $send, string $path) use (&$open, &$most): void {
                if ($path === '/upload') {
                    return; // answered when its body has come
                }
                $open[$stream] = true;
                $most = max($most, count($open));
                async(static function () use (&$open, $stream, $send): void { // streams answered at once, not in turn
                    delay(0.05);
                    unset($open[$stream]);
                    $send(FrameWriter::headers($stream, Hpack::encode([[':status', '200']]), true, 16_384));
                });
            },
            [FrameWriter::SETTINGS_MAX_CONCURRENT_STREAMS => 1, FrameWriter::SETTINGS_INITIAL_WINDOW_SIZE => 1000],
            static function (Frame $frame, Closure $send) use (&$granted, &$received, &$overrun): void {
                if ($frame->type !== Frame::DATA) {
                    return;
                }
                $granted[$frame->stream] ??= 1000;
                $received[$frame->stream] = ($received[$frame->stream] ?? 0) + strlen($frame->payload);
                $received[0] += strlen($frame->payload);
                foreach ([$frame->stream, 0] as $id) {
                    if ($received[$id] > $granted[$id]) {
                        $overrun[] = $id;
                    }
                }
                // a little more at a time, the connection's only after its window is used up
                $send(FrameWriter::windowUpdate($frame->stream, 1000));
                $granted[$frame->stream] += 1000;
                if ($received[0] === $granted[0]) {
                    $send(FrameWriter::windowUpdate(0, 50_000));
                    $granted[0] += 50_000;
                }
                if ($frame->has(Frame::END_STREAM)) {
                    $send(FrameWriter::headers($frame->stream, Hpack::encode([[':status', '201']]), true, 16_384));
                }
            },
        );
        $client = new HttpClient(new ClientLimits(connectionsPerHost: 1, inactivityTimeout: 5.0), Tls::client($this->directory . '/cert.pem'));

        $statuses = await(array_map(static fn(int $i) => async(static fn(): int => $client->request(new Request("{$url}/{$i}"))->getStatus()), range(1, 4)));
        self::assertSame([200, 200, 200, 200], array_values($statuses));
        self::assertSame(1, $most, 'one stream at a time, as the server said');

        self::assertSame(201, $client->request(new Request("{$url}/upload", 'POST', str_repeat('w', 150_000)))->getStatus());
        self::assertSame([], $overrun, 'never past a window');
    }

    public function testWithoutALimitFromTheServerRequestsGoAtOnce(): void
    {
        $open = [];
        $most = 0;
        $url = $this->script(static function (int $connection, int $stream, Closure $send) use (&$open, &$most): void {
            $open[$stream] = true;
            $most = max($most, count($open));
            async(static function () use (&$open, $stream, $send): void {
                delay(0.05);
                unset($open[$stream]);
                $send(FrameWriter::headers($stream, Hpack::encode([[':status', '200']]), true, 16_384));
            });
        }, settings: []);
        $client = $this->client();

        await(array_map(static fn(int $i) => async(static fn(): int => $client->request(new Request("{$url}/{$i}"))->getStatus()), range(1, 4)));
        self::assertSame(4, $most, 'all four on one connection at once, once its SETTINGS came');
    }

    public function testAHeadAnswerEndsWithItsHeadersAndControlFramesAreAnswered(): void
    {
        $seen = [];
        $url = $this->script(
            static function (int $connection, int $stream, Closure $send): void {
                $send(FrameWriter::frame(Frame::PING, 0, 0, '12345678'));
                $send(FrameWriter::headers($stream, Hpack::encode([[':status', '200'], ['content-length', '10']]), false, 16_384)); // and no END_STREAM
            },
            observe: static function (Frame $frame) use (&$seen): void {
                if ($frame->has(Frame::ACK) && in_array($frame->type, [Frame::SETTINGS, Frame::PING], true)) {
                    $seen[] = $frame->type === Frame::PING ? 'ping ' . $frame->payload : 'settings';
                }
            },
        );
        $client = new HttpClient(new ClientLimits(inactivityTimeout: 1.0), Tls::client($this->directory . '/cert.pem'));

        $response = $client->request(new Request($url, 'HEAD'));
        self::assertSame('', $response->getBody()->buffer());
        delay(0.05);
        self::assertSame(['settings', 'ping 12345678'], $seen);
    }

    public function testAnIdleHttp2ConnectionDoesNotKeepTheProgramRunning(): void
    {
        $url = $this->script(static function (int $connection, int $stream, Closure $send): void {
            $send(FrameWriter::headers($stream, Hpack::encode([[':status', '200']]), false, 16_384) . FrameWriter::data($stream, 'idle', true, 16_384));
        });
        // the scripted server's sockets are unreferenced: what is new and referenced is the client's (callbacks
        // left by earlier tests are not counted, as they may end meanwhile)
        $before = EventLoop::getIdentifiers();

        self::assertSame('idle', $this->client()->request(new Request($url))->getBody()->buffer());
        delay(0.05);
        $new = array_filter(array_diff(EventLoop::getIdentifiers(), $before), static fn(string $id): bool => EventLoop::isEnabled($id) && EventLoop::isReferenced($id));
        self::assertSame([], array_values($new), 'the idle connection keeps nothing referenced');
    }

    public function testAWholeConnectionWindowIsGivenBack(): void
    {
        $this->start();
        $client = new HttpClient(new ClientLimits(responseBytes: 32 * 1024 * 1024), Tls::client($this->directory . '/cert.pem'));
        $started = hrtime(true);
        $response = $client->request(new Request("{$this->base}/sized/" . (20 * 1024 * 1024)));

        $bytes = 0;
        while (null !== $piece = $response->getBody()->read()) {
            $bytes += strlen($piece);
        }
        self::assertSame(20 * 1024 * 1024, $bytes, 'more than the 16 MiB first allowed');
        // Half of F118's 12 s: a shared CI runner took 3.2 s for this once (Windows), most machines take well under one.
        self::assertLessThan(6.0, (hrtime(true) - $started) / 1e9, 'F118: it took 12 s while the server copied the rest after every frame');
    }

    private function client(): HttpClient
    {
        return $this->client ??= new HttpClient(new ClientLimits(inactivityTimeout: 5.0), Tls::client($this->directory . '/cert.pem'));
    }

    /** @param Closure(): mixed $request */
    private function failsWith(Closure $request, string $expected): void
    {
        try {
            $request();
            self::fail("it was answered; expected: {$expected}");
        } catch (HttpClientException $error) {
            self::assertStringContainsString($expected, $error->getMessage());
        }
    }

    private function certificate(): void
    {
        $certificate = SelfSignedCertificate::create($this->directory);
        rename($certificate->getCertFile(), $this->directory . '/cert.pem');
        rename($certificate->getKeyFile(), $this->directory . '/key.pem');
    }

    private function start(): void
    {
        $this->certificate();
        $server = new HttpServer(new Logger('test', [new NullHandler()]));
        $server->addMiddleware(new readonly class ($this) implements Middleware {
            public function __construct(private HttpClientHttp2Test $test) {}

            public function handleRequest(ServerRequest $request, RequestHandler $requestHandler): ServerResponse
            {
                $this->test->counted($request->getClient()->getId());

                return $requestHandler->handleRequest($request);
            }
        });
        $server->route('GET', '/hello', static fn(): ServerResponse => new ServerResponse(body: 'hello'));
        $server->route('GET', '/to-hello', static fn(): ServerResponse => new ServerResponse(302, ['location' => '/hello']));
        $server->route('GET', '/slow', static function (): ServerResponse {
            delay(5.0);

            return new ServerResponse(body: 'slow');
        });
        $server->route('GET', '/sized/{bytes}', static fn(ServerRequest $r): ServerResponse => new ServerResponse(body: str_repeat('s', (int) Router::parameters($r)['bytes'])));
        $server->route('GET', '/declared/{bytes}', static fn(ServerRequest $r): ServerResponse => new ServerResponse(headers: ['content-length' => Router::parameters($r)['bytes']], body: str_repeat('d', (int) Router::parameters($r)['bytes'])));
        $server->route('GET', '/streamed', static fn(): ServerResponse => new ServerResponse(body: new ReadableIterableStream(array_fill(0, 20, str_repeat('t', 10_000)))));
        $echo = static fn(ServerRequest $r): ServerResponse => new ServerResponse(headers: ['x-method' => $r->getMethod()], body: $r->getMethod() . ' ' . strlen($r->getBody()->buffer()));
        $server->route('POST', '/echo', $echo);
        $server->route('GET', '/echo', $echo);
        $server->expose('127.0.0.1:0', Tls::server($this->directory . '/cert.pem', $this->directory . '/key.pem'));
        $server->start();
        $this->server = $server;
        $address = $server->addresses()[0];
        $this->base = 'https://localhost:' . substr($address, (int) strrpos($address, ':') + 1);
    }

    /** @internal called by the counting middleware */
    public function counted(int $connection): void
    {
        $this->connections[$connection] = ($this->connections[$connection] ?? 0) + 1;
    }

    /**
     * A scripted HTTP/2 server over TLS: settles the settings, then hands each request's stream to `$answer`.
     *
     * @param Closure(int, int, Closure(string): void, string): void $answer the connection's number, the stream, a
     *        writer, and the request's path
     * @param array<int, int> $settings the server's SETTINGS
     * @param Closure(Frame, Closure(string): void): void|null $observe sees every frame from the client first
     */
    private function script(Closure $answer, array $settings = [FrameWriter::SETTINGS_MAX_CONCURRENT_STREAMS => 10], ?Closure $observe = null): string
    {
        $this->certificate();
        $tls = Tls::server($this->directory . '/cert.pem', $this->directory . '/key.pem')->withApplicationLayerProtocols(['h2']);
        $this->raw = (new SocketNetwork())->listen('tcp://127.0.0.1:0', tls: $tls);
        $this->raw->unreference();
        $raw = $this->raw;
        $connections = 0;
        async(static function () use ($raw, $answer, $settings, $observe, &$connections): void {
            while ($socket = $raw->accept()) {
                $number = ++$connections;
                async(static function () use ($socket, $answer, $number, $settings, $observe): void {
                    self::scripted($socket, $answer, $number, $settings, $observe);
                });
            }
        });

        $address = $raw->getAddress()->toString();

        return 'https://localhost:' . substr($address, (int) strrpos($address, ':') + 1);
    }

    /**
     * @param Closure(int, int, Closure(string): void, string): void $answer
     * @param array<int, int> $settings
     * @param Closure(Frame, Closure(string): void): void|null $observe
     */
    private static function scripted(Socket $socket, Closure $answer, int $number, array $settings, ?Closure $observe): void
    {
        $socket->unreference();
        try {
            $socket->setupTls(new TimeoutCancellation(5));
            $buffer = '';
            while (strlen($buffer) < 24 && ($chunk = $socket->read()) !== null) {
                $buffer .= $chunk;
            }
            $socket->write(FrameWriter::settings($settings));
            $reader = new FrameReader();
            $hpack = new Hpack();
            $frames = $reader->feed(substr($buffer, 24));
            $send = static fn(string $bytes) => $socket->write($bytes);
            while (true) {
                foreach ($frames as $frame) {
                    if ($observe !== null) {
                        $observe($frame, $send);
                    }
                    if ($frame->type === Frame::SETTINGS && !$frame->has(Frame::ACK)) {
                        $socket->write(FrameWriter::settingsAck());
                    } elseif ($frame->type === Frame::HEADERS) {
                        $path = '';
                        foreach ($hpack->decode($frame->payload) as [$name, $value]) {
                            if ($name === ':path') {
                                $path = $value;
                            }
                        }
                        $answer($number, $frame->stream, $send, $path);
                    }
                }
                $chunk = $socket->read();
                if ($chunk === null) {
                    return;
                }
                $frames = $reader->feed($chunk);
            }
        } catch (StreamException) {
            // the client went away
        }
    }
}
