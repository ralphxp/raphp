<?php

declare(strict_types=1);

namespace Raphp\Tests\Http\Server;

use Closure;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\AbstractLogger;

use function Raphp\Async\async;
use function Raphp\Async\delay;

use Raphp\Http\Server\ClosureRequestHandler;
use Raphp\Http\Server\HttpErrorException;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Http\Server\Server;
use Raphp\Http\ServerLimits;
use Raphp\Network\SelfSignedCertificate;
use Raphp\Network\SocketNetwork;
use Raphp\Network\Tls;
use Raphp\Socket\Socket;
use Raphp\Stream\ReadableIterableStream;
use Raphp\Tests\Support\AsyncTestCase;

/** Raphp's HTTP/1.1 server core (plan P10.4c), spoken to in raw bytes. */
final class ServerTest extends AsyncTestCase
{
    private ?Server $server = null;

    /** @var \ArrayObject<int, string> */
    private \ArrayObject $logged;

    /** @var \WeakMap<Socket, string> bytes read past a response, for the next one */
    private \WeakMap $leftover;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logged = new \ArrayObject();
        $this->leftover = new \WeakMap();
    }

    protected function tearDown(): void
    {
        $this->server?->stop(0.1);
        $this->server = null;
        parent::tearDown();
    }

    public function testConnectionsFromThisMachineAreNotLimitedPerIp(): void
    {
        $address = $this->start(static fn(): Response => new Response(200, [], 'ok'), new ServerLimits(connectionsPerIp: 1));
        $sockets = [$this->connect($address), $this->connect($address), $this->connect($address)];
        foreach ($sockets as $socket) {
            $socket->write("GET / HTTP/1.1\r\nHost: a\r\n\r\n");
            self::assertSame([200, 'ok'], self::parts($this->readResponse($socket)));
        }
    }

    public function testKeepAliveAndPipelining(): void
    {
        $address = $this->start(static fn(Request $request): Response => new Response(200, ['content-type' => 'text/plain'], 'path ' . $request->getUri()->getPath()));
        $socket = $this->connect($address);

        $socket->write("GET /one HTTP/1.1\r\nHost: a\r\n\r\n");
        self::assertSame([200, 'path /one'], self::parts($this->readResponse($socket)));
        $socket->write("GET /two HTTP/1.1\r\nHost: a\r\n\r\nGET /three HTTP/1.1\r\nHost: a\r\n\r\n");
        self::assertSame([200, 'path /two'], self::parts($this->readResponse($socket)), 'the same connection');
        $third = $this->readResponse($socket);
        self::assertSame([200, 'path /three'], self::parts($third), 'pipelined: answered in order');
        self::assertStringContainsString("content-length: 11\r\n", $third);
        self::assertStringContainsString("\r\ndate: ", $third);
    }

    public function testBodiesInAndOut(): void
    {
        $address = $this->start(static fn(Request $request): Response => new Response(200, [], 'got ' . $request->getBody()->buffer()));
        $socket = $this->connect($address);

        $socket->write("POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 5\r\n\r\nhello");
        self::assertSame([200, 'got hello'], self::parts($this->readResponse($socket)));
        $socket->write("POST / HTTP/1.1\r\nHost: a\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n2\r\nde\r\n0\r\n\r\n");
        self::assertSame([200, 'got abcde'], self::parts($this->readResponse($socket)));
    }

    public function testALargeUploadArrivesWhole(): void
    {
        $address = $this->start(static fn(Request $request): Response => new Response(200, [], md5($request->getBody()->buffer())), new ServerLimits(bodyBytes: 8 << 20));
        $payload = random_bytes(4 << 20);
        $socket = $this->connect($address);
        async(static fn() => $socket->write("PUT /file HTTP/1.1\r\nHost: a\r\nContent-Length: " . strlen($payload) . "\r\n\r\n" . $payload));

        self::assertSame([200, md5($payload)], self::parts($this->readResponse($socket)));
    }

    public function testABodyOverTheLimitIs413AndTheConnectionCloses(): void
    {
        $address = $this->start(static fn(Request $request): Response => new Response(200, [], (string) strlen($request->getBody()->buffer())), new ServerLimits(bodyBytes: 10));

        $declared = $this->connect($address);
        $declared->write("POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 11\r\n\r\n");
        $answer = self::readAll($declared);
        self::assertSame(413, self::parts($answer)[0], 'refused from its length, before any of it is read');
        self::assertStringContainsString("connection: close\r\n", $answer);

        $chunked = $this->connect($address);
        $chunked->write("POST / HTTP/1.1\r\nHost: a\r\nTransfer-Encoding: chunked\r\n\r\n6\r\nabcdef\r\n6\r\nghijkl\r\n0\r\n\r\n");
        self::assertSame(413, self::parts(self::readAll($chunked))[0], 'a chunked body stopped when it passes the limit');
    }

    public function testAStreamedResponseIsChunkedOrEndsTheConnection(): void
    {
        $address = $this->start(static fn(): Response => new Response(200, [], new ReadableIterableStream(['one ', 'two ', 'three'])));

        $socket = $this->connect($address);
        $socket->write("GET / HTTP/1.1\r\nHost: a\r\n\r\n");
        $answer = $this->readResponse($socket);
        self::assertStringContainsString("transfer-encoding: chunked\r\n", $answer);
        self::assertSame([200, 'one two three'], self::parts($answer));

        $old = $this->connect($address);
        $old->write("GET / HTTP/1.0\r\nConnection: keep-alive\r\n\r\n");
        $answer = self::readAll($old);
        self::assertStringContainsString("connection: close\r\n", $answer, 'HTTP/1.0 without a length: the end of the connection ends the body');
        self::assertStringEndsWith("\r\n\r\none two three", $answer);
    }

    public function testHeadAndBodilessStatusesSendNoBody(): void
    {
        $address = $this->start(static fn(Request $request): Response => new Response($request->getUri()->getPath() === '/empty' ? 204 : 200, [], 'a body'));
        $socket = $this->connect($address);

        $socket->write("HEAD / HTTP/1.1\r\nHost: a\r\n\r\nGET /empty HTTP/1.1\r\nHost: a\r\n\r\nGET / HTTP/1.1\r\nHost: a\r\n\r\n");
        $head = $this->readResponse($socket, head: true);
        self::assertSame(200, self::parts($head)[0]);
        self::assertStringEndsWith("\r\n\r\n", $head, 'no body after a HEAD');
        $empty = $this->readResponse($socket, head: true);
        self::assertSame(204, self::parts($empty)[0]);
        self::assertStringNotContainsString('content-length', $empty);
        self::assertSame([200, 'a body'], self::parts($this->readResponse($socket)), 'the connection went on');
    }

    public function testExpectContinue(): void
    {
        $address = $this->start(static function (Request $request): Response {
            if ($request->getUri()->getPath() === '/refuse') {
                return new Response(401, [], 'no');
            }

            return new Response(200, [], 'got ' . $request->getBody()->buffer());
        });

        $socket = $this->connect($address);
        $socket->write("POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 4\r\nExpect: 100-continue\r\n\r\n");
        self::assertSame("HTTP/1.1 100 Continue\r\n\r\n", $socket->read(), 'sent when the handler reads the body');
        $socket->write('data');
        self::assertSame([200, 'got data'], self::parts($this->readResponse($socket)));

        $refused = $this->connect($address);
        $refused->write("POST /refuse HTTP/1.1\r\nHost: a\r\nContent-Length: 4\r\nExpect: 100-continue\r\n\r\n");
        $answer = self::readAll($refused);
        self::assertStringStartsWith('HTTP/1.1 401', $answer, 'not read: no 100, the answer at once, and the connection closed');
        self::assertStringContainsString("connection: close\r\n", $answer, 'and the answer says so');

        $odd = $this->connect($address);
        $odd->write("GET / HTTP/1.1\r\nHost: a\r\nExpect: something-else\r\n\r\n");
        self::assertSame(417, self::parts(self::readAll($odd))[0]);
    }

    public function testMalformedRequestsAndHandlerErrors(): void
    {
        $address = $this->start(static fn(Request $request): Response => match ($request->getUri()->getPath()) {
            '/forbidden' => throw new HttpErrorException(403, 'not yours'),
            '/broken' => throw new \RuntimeException('a bug'),
            default => new Response(),
        });

        foreach (["GET / HTTP/1.1\r\n\r\n" => 400, "GET / HTTP/1.1\r\nHost: a\r\nHost: b\r\n\r\n" => 400, "GET / HTTP/1.1\r\nHost: a\r\nContent-Length: 1\r\nTransfer-Encoding: chunked\r\n\r\n" => 400, "GET nope HTTP/1.1\r\nHost: a\r\n\r\n" => 400] as $wire => $status) {
            $socket = $this->connect($address);
            $socket->write($wire);
            $answer = self::readAll($socket);
            self::assertSame($status, self::parts($answer)[0], $wire);
            self::assertStringContainsString("connection: close\r\n", $answer);
        }
        $socket = $this->connect($address);
        $socket->write("GET /forbidden HTTP/1.1\r\nHost: a\r\n\r\nGET /broken HTTP/1.1\r\nHost: a\r\n\r\n");
        $forbidden = $this->readResponse($socket);
        self::assertSame(403, self::parts($forbidden)[0]);
        self::assertStringContainsString('not yours', $forbidden);
        $broken = $this->readResponse($socket);
        self::assertSame(500, self::parts($broken)[0]);
        self::assertStringNotContainsString('a bug', $broken, 'the error is logged, not shown');
        self::assertStringContainsString('a bug', implode("\n", $this->logged->getArrayCopy()));
    }

    public function testConnectionCloseAndHttp10(): void
    {
        $address = $this->start(static fn(): Response => new Response(200, [], 'x'));

        foreach (["GET / HTTP/1.1\r\nHost: a\r\nConnection: close\r\n\r\n", "GET / HTTP/1.0\r\n\r\n"] as $wire) {
            $socket = $this->connect($address);
            $socket->write($wire);
            self::assertStringContainsString("connection: close\r\n", self::readAll($socket), 'and the server closed it: ' . $wire);
        }
        $kept = $this->connect($address);
        $kept->write("GET / HTTP/1.0\r\nConnection: keep-alive\r\n\r\n");
        self::assertStringContainsString("connection: keep-alive\r\n", $this->readResponse($kept));
        $kept->write("GET / HTTP/1.0\r\n\r\n");
        self::assertSame([200, 'x'], self::parts(self::readAll($kept)));
    }

    public function testSlowAndIdleClientsAreCutOff(): void
    {
        $address = $this->start(static fn(): Response => new Response(), new ServerLimits(streamTimeout: 1, connectionTimeout: 1));

        $slow = $this->connect($address);
        $slow->write("GET / HTTP/1.1\r\nHo");
        $started = hrtime(true);
        $answer = self::readAll($slow);
        self::assertSame(408, self::parts($answer)[0], 'a head not finished in time');
        self::assertLessThan(2.5, (hrtime(true) - $started) / 1e9);

        $idle = $this->connect($address);
        $idle->write("GET / HTTP/1.1\r\nHost: a\r\n\r\n");
        $this->readResponse($idle);
        $started = hrtime(true);
        self::assertNull($idle->read(), 'an idle connection is closed');
        self::assertLessThan(2.5, (hrtime(true) - $started) / 1e9);
    }

    public function testAHandlerThatSaysCloseEndsTheConnection(): void
    {
        $address = $this->start(static fn(): Response => new Response(200, ['connection' => 'close'], 'bye'));
        $socket = $this->connect($address);
        $socket->write("GET / HTTP/1.1\r\nHost: a\r\n\r\n");

        $answer = self::readAll($socket);

        self::assertSame([200, 'bye'], self::parts($answer));
        self::assertStringContainsString("connection: close\r\n", $answer);
    }

    public function testAClientThatDoesNotReadIsCutOff(): void
    {
        /** @var \ArrayObject<int, bool> $released */
        $released = new \ArrayObject();
        $address = $this->start(static fn(): Response => new Response(200, [], new ReadableIterableStream((static function () use ($released): \Generator {
            try {
                while (true) {
                    yield str_repeat('x', 65_536);
                }
            } finally {
                $released[] = true;
            }
        })())), new ServerLimits(streamTimeout: 1));
        $socket = $this->connect($address);
        $socket->write("GET / HTTP/1.1\r\nHost: a\r\n\r\n");

        delay(2.5); // never read: the server's writes stop going out

        self::assertCount(1, $released, 'the connection was closed and the response let go');
    }

    public function testAnUploadIsNotReadFasterThanTheHandlerTakesIt(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows grows loopback socket buffers to megabytes, so the upload is in the kernel before the handler reads');
        }
        $address = $this->start(static function (Request $request): Response {
            delay(0.3);

            return new Response(200, [], md5($request->getBody()->buffer()));
        }, new ServerLimits(bodyBytes: 32 << 20));
        $payload = random_bytes(16 << 20);
        $socket = $this->connect($address);
        /** @var \ArrayObject<int, bool> $written */
        $written = new \ArrayObject();
        async(static function () use ($socket, $payload, $written): void {
            $socket->write("POST / HTTP/1.1\r\nHost: a\r\nContent-Length: " . strlen($payload) . "\r\n\r\n" . $payload);
            $written[] = true;
        });

        delay(0.2);
        self::assertCount(0, $written, 'the handler has not read yet: the upload waits, it is not held in memory');
        self::assertSame([200, md5($payload)], self::parts($this->readResponse($socket)));
        self::assertCount(1, $written);
    }

    public function testTheIdleAndHeadTimeoutsAreEachTheirOwn(): void
    {
        $address = $this->start(static fn(): Response => new Response(200, [], 'ok'), new ServerLimits(streamTimeout: 1, connectionTimeout: 5));

        $kept = $this->connect($address);
        $kept->write("GET / HTTP/1.1\r\nHost: a\r\n\r\n");
        $this->readResponse($kept);
        delay(1.6); // idle longer than the stream timeout, shorter than the idle one
        $kept->write("GET / HTTP/1.1\r\nHost: a\r\n\r\n");
        self::assertSame([200, 'ok'], self::parts($this->readResponse($kept)), 'still open: idle has its own, longer timeout');

        $slow = $this->connect($address);
        $slow->write("GET / HTTP/1.1\r\nHo");
        $started = hrtime(true);
        self::assertSame(408, self::parts(self::readAll($slow))[0]);
        self::assertLessThan(2.5, (hrtime(true) - $started) / 1e9, 'a head once begun has the stream timeout, not the idle one');
    }

    public function testAnUpgradeHandsOverTheSocketWithTheBytesAlreadyRead(): void
    {
        $address = $this->start(static function (Request $request): Response {
            $response = new Response(200, ['upgrade' => 'echo', 'connection' => 'Upgrade']);
            $response->upgrade(static function (Socket $socket): void {
                $socket->write('<' . $socket->read(limit: 2) . '>'); // a limited read is limited, the early bytes too
                while (($chunk = $socket->read()) !== null) {
                    $socket->write(strtoupper($chunk));
                }
            });

            return $response;
        });
        $socket = $this->connect($address);

        $socket->write("GET / HTTP/1.1\r\nHost: a\r\nUpgrade: echo\r\nConnection: Upgrade\r\n\r\nearly");
        $answer = '';
        while (!str_contains($answer, 'RLY')) {
            $answer .= $socket->read() ?? self::fail('closed: ' . $answer);
        }
        self::assertStringStartsWith("HTTP/1.1 101 Switching Protocols\r\n", $answer);
        self::assertStringContainsString("upgrade: echo\r\n", $answer);
        self::assertStringContainsString('<ea>', $answer);
        $socket->write('later');
        self::assertSame('LATER', $socket->read());
    }

    public function testConnectionsPerIpAndRequestsAtOnce(): void
    {
        /** @var \ArrayObject<int, string> $order */
        $order = new \ArrayObject();
        $address = $this->start(static function (Request $request) use ($order): Response {
            $order[] = 'start ' . $request->getUri()->getPath();
            delay(0.05);
            $order[] = 'end ' . $request->getUri()->getPath();

            return new Response();
        }, new ServerLimits(connectionsPerIp: 2, concurrentRequests: 1), limitLoopback: true);

        $a = $this->connect($address);
        $b = $this->connect($address);
        $c = $this->connect($address);
        self::assertNull($c->read(), 'a third connection from the same IP is closed at once');
        $a->write("GET /a HTTP/1.1\r\nHost: a\r\n\r\n");
        $b->write("GET /b HTTP/1.1\r\nHost: a\r\n\r\n");
        $this->readResponse($a);
        $this->readResponse($b);
        self::assertSame(['start /a', 'end /a', 'start /b', 'end /b'], $order->getArrayCopy(), 'one request at a time');
    }

    #[Group('timing')] // F128: on a runner with coarse timers this measures the runner
    public function testStopLetsARequestInProgressFinish(): void
    {
        $address = $this->start(static function (): Response {
            delay(0.1);

            return new Response(200, [], 'finished');
        });
        $busy = $this->connect($address);
        $idle = $this->connect($address);
        $busy->write("GET / HTTP/1.1\r\nHost: a\r\n\r\n");
        delay(0.02);
        $server = $this->server;
        self::assertNotNull($server);
        $started = hrtime(true);

        $server->stop(2.0);

        self::assertGreaterThan(0.06, (hrtime(true) - $started) / 1e9, 'stop() returned once the request in progress was answered');
        self::assertNull($idle->read(), 'a connection that never sent a request is closed (after a second at most)');
        self::assertSame([200, 'finished'], self::parts(self::readAll($busy)), 'the request in progress is answered, then the connection closed');
        $this->server = null;
    }

    public function testStopServesTheConnectionsWaitingToBeAccepted(): void
    {
        $address = $this->start(static fn(Request $request): Response => new Response(200, [], $request->getUri()->getPath()));
        $server = $this->server;
        self::assertNotNull($server);
        $clients = [];
        for ($i = 0; $i < 3; $i++) {
            // blocking calls: the server's loop does not run, so they are still in the listener's queue when it stops
            $client = stream_socket_client("tcp://{$address}", $code, $message, 5.0);
            self::assertIsResource($client, $message ?? '');
            fwrite($client, "GET /{$i} HTTP/1.1\r\nHost: a\r\nConnection: close\r\n\r\n");
            $clients[] = $client;
        }

        $server->stop(2.0);
        $this->server = null;

        foreach ($clients as $i => $client) {
            stream_set_timeout($client, 5);
            self::assertSame([200, "/{$i}"], self::parts((string) stream_get_contents($client)), "connection {$i}, accepted as the server stopped");
            fclose($client);
        }
    }

    public function testStopWaitsForTheFirstRequestOfAConnectionJustMade(): void
    {
        $address = $this->start(static fn(): Response => new Response(200, [], 'late'));
        $server = $this->server;
        self::assertNotNull($server);
        $late = $this->connect($address);
        $used = $this->connect($address);
        $used->write("GET / HTTP/1.1\r\nHost: a\r\n\r\n");
        self::assertSame([200, 'late'], self::parts($this->readResponse($used)));
        delay(0.05); // both accepted; $used is idle between requests

        $stopped = async(static fn() => $server->stop(5.0));
        delay(0.1);
        $late->write("GET / HTTP/1.1\r\nHost: a\r\n\r\n");
        $stopped->await();
        $this->server = null;

        self::assertSame([200, 'late'], self::parts(self::readAll($late)), 'its first request answered, then closed');
        self::assertNull($used->read(), 'an idle connection that had its requests is closed at once');
    }

    public function testStopWaitsASecondAtMostForAFirstRequest(): void
    {
        $address = $this->start(static fn(): Response => new Response(200, [], 'never'));
        $server = $this->server;
        self::assertNotNull($server);
        $silent = $this->connect($address);
        delay(0.05);
        $started = hrtime(true);

        $server->stop(5.0);
        $this->server = null;

        $seconds = (hrtime(true) - $started) / 1e9;
        self::assertGreaterThan(0.9, $seconds);
        self::assertLessThan(3.0, $seconds, 'not the whole grace');
        self::assertNull($silent->read());
    }

    public function testOverTls(): void
    {
        $directory = sys_get_temp_dir() . '/raphp-server-tls-' . bin2hex(random_bytes(4));
        mkdir($directory);
        try {
            $certificate = SelfSignedCertificate::create($directory);
            $address = $this->start(static fn(Request $request): Response => new Response(200, [], $request->getUri()->getScheme() . ' ' . $request->getClient()->getTlsInfo()?->getVersion()), tls: Tls::server($certificate->getCertFile(), $certificate->getKeyFile()));
            $socket = (new SocketNetwork())->connect('tcp://' . $address, tls: Tls::client($certificate->getCertFile())->withPeerName('localhost'));
            $socket->write("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n");

            self::assertMatchesRegularExpression('/\Ahttps TLSv1\.[23]\z/', self::parts($this->readResponse($socket))[1]);
        } finally {
            $files = glob("{$directory}/*");
            array_map('unlink', $files === false ? [] : $files);
            rmdir($directory);
        }
    }

    /** @param Closure(Request): Response $handler */
    private function start(Closure $handler, ServerLimits $limits = new ServerLimits(), ?\Raphp\Socket\ServerTlsContext $tls = null, bool $limitLoopback = false): string
    {
        $logger = new class ($this->logged) extends AbstractLogger {
            /** @param \ArrayObject<int, string> $logged */
            public function __construct(private readonly \ArrayObject $logged) {}

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->logged[] = (string) $message;
            }
        };
        $this->server = new Server($logger, $limits, limitLoopback: $limitLoopback);
        $this->server->expose('tcp://127.0.0.1:0', $tls);
        $this->server->start(new ClosureRequestHandler($handler));

        return (string) $this->server->getAddresses()[0];
    }

    private function connect(string $address): Socket
    {
        return (new SocketNetwork())->connect('tcp://' . $address);
    }

    /** One response: its head, and its body by its length or by its chunks (decoded). */
    private function readResponse(Socket $socket, bool $head = false): string
    {
        $buffer = $this->leftover[$socket] ?? '';
        while (!str_contains($buffer, "\r\n\r\n")) {
            $buffer .= $socket->read() ?? self::fail('closed before a head: ' . $buffer);
        }
        $end = (int) strpos($buffer, "\r\n\r\n");
        $headText = substr($buffer, 0, $end + 4);
        $rest = substr($buffer, $end + 4);
        $body = '';
        if (!$head && preg_match('/content-length: (\d+)/i', $headText, $match) === 1) {
            $length = (int) $match[1];
            while (strlen($rest) < $length) {
                $rest .= $socket->read() ?? self::fail('closed in a body');
            }
            $body = substr($rest, 0, $length);
            $rest = substr($rest, $length);
        } elseif (!$head && str_contains($headText, 'transfer-encoding: chunked')) {
            while (true) {
                $line = strpos($rest, "\r\n");
                if ($line === false) {
                    $rest .= $socket->read() ?? self::fail('closed in chunks');

                    continue;
                }
                $size = (int) hexdec(substr($rest, 0, $line));
                while (strlen($rest) < $line + 2 + $size + 2) {
                    $rest .= $socket->read() ?? self::fail('closed in a chunk');
                }
                $body .= substr($rest, $line + 2, $size);
                $rest = substr($rest, $line + 2 + $size + 2);
                if ($size === 0) {
                    break;
                }
            }
        }
        $this->leftover[$socket] = $rest;

        return $headText . $body;
    }

    private static function readAll(Socket $socket): string
    {
        $all = '';
        while (($chunk = $socket->read()) !== null) {
            $all .= $chunk;
        }

        return $all;
    }

    /** @return array{int, string} the status and the body */
    private static function parts(string $response): array
    {
        $end = strpos($response, "\r\n\r\n");

        return [(int) substr($response, 9, 3), $end === false ? '' : substr($response, $end + 4)];
    }
}
