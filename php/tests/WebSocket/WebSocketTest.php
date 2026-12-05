<?php

declare(strict_types=1);

namespace Raphp\Tests\WebSocket;

use Closure;
use InvalidArgumentException;
use LogicException;

use function Raphp\Async\async;
use function Raphp\Async\delay;

use Raphp\Async\TimeoutCancellation;
use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\LogLevel;
use Raphp\Core\Logging\MemoryHandler;
use Raphp\Http\HttpServer;
use Raphp\Http\Server\Request;
use Raphp\Network\NetworkException;
use Raphp\Network\SocketNetwork;
use Raphp\Socket\Socket;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\WebSocket\Broadcaster;
use Raphp\WebSocket\WebSocketClient;
use Raphp\WebSocket\WebSocketCloseCode;
use Raphp\WebSocket\WebSocketClosedException;
use Raphp\WebSocket\WebSocketCloseInfo;
use Raphp\WebSocket\WebSocketConnection;
use Raphp\WebSocket\WebSocketConnector;
use Raphp\WebSocket\WebSocketEndpoint;
use Raphp\WebSocket\WebSocketLimits;
use RuntimeException;

/**
 * WebSocket (plan P7.4) on the P7.2 server, with the connector as client, on localhost: echo, order, a client that
 * stops reading, a dropped client, closing both ways, origins, errors and limits.
 */
final class WebSocketTest extends AsyncTestCase
{
    private MemoryHandler $logs;

    private ?HttpServer $server = null;

    private string $url = '';

    /** @var array<int, WebSocketClient> the server-side connections, by id */
    private array $clients = [];

    /** @var array<int, WebSocketCloseInfo> how each server-side connection closed, by id */
    private array $closed = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->logs = new MemoryHandler();
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        self::assertSame([], $this->loopErrors);
        parent::tearDown();
    }

    public function testAnEchoRoundTrip(): void
    {
        $this->start(self::echo(...));
        $connection = (new WebSocketConnector())->connect($this->url);

        $connection->sendText('héllo');
        $text = $connection->receive();
        self::assertNotNull($text);
        self::assertSame('héllo', $text->buffer());
        self::assertTrue($text->isText());

        $connection->sendBinary("\x00\xff\x01");
        $binary = $connection->receive();
        self::assertNotNull($binary);
        self::assertSame("\x00\xff\x01", $binary->buffer());
        self::assertTrue($binary->isBinary());
        $connection->close();
    }

    public function testTenThousandMessagesArriveInOrder(): void
    {
        $this->start(self::echo(...));
        $connection = (new WebSocketConnector())->connect($this->url);

        $sending = async(static function () use ($connection): void {
            for ($i = 0; $i < 10_000; ++$i) {
                $connection->sendText((string) $i);
            }
        });
        for ($i = 0; $i < 10_000; ++$i) {
            $message = $connection->receive(new TimeoutCancellation(5.0));
            self::assertNotNull($message);
            $got = $message->buffer();
            if ($got !== (string) $i) {
                self::fail("message {$i} arrived as {$got}");
            }
        }
        $sending->await();
        $connection->close();
        self::addToAssertionCount(10_000);
    }

    public function testAClientThatStopsReadingIsDroppedAndTheServerHoldsNoMoreThanItsBudget(): void
    {
        $broadcaster = new Broadcaster(queueBytes: 1024 * 1024);
        $this->start(static function (WebSocketClient $client) use ($broadcaster): void {
            $broadcaster->add($client);
            while ($client->receive() !== null) {
            }
        });
        $connector = new WebSocketConnector();
        $stalled = $connector->connect($this->url); // never read from
        $reader = $connector->connect($this->url);
        $this->eventually(static fn(): bool => $broadcaster->count() === 2);
        $stalledId = $this->serverId($stalled);
        $readerId = $this->serverId($reader);
        self::assertSame([$stalledId, $readerId], $broadcaster->clientIds());
        self::assertSame(1, $broadcaster->sendText('not for the reader', [$readerId]), 'except leaves a connection out');
        self::assertSame(2, $broadcaster->sendText('for both'));

        $received = 0;
        $reading = async(static function () use ($reader, &$received): void {
            while ($message = $reader->receive()) {
                if (strlen($message->buffer()) === 64 * 1024) {
                    ++$received;
                }
            }
        });
        $before = memory_get_usage();
        $most = 0;
        $chunk = str_repeat('m', 64 * 1024);
        for ($i = 0; $i < 400; ++$i) { // 25 MiB to each
            $broadcaster->sendText($chunk);
            $most = max($most, $broadcaster->queuedBytes($stalledId));
            while ($broadcaster->queuedBytes($readerId) > 512 * 1024) {
                delay(0.002);
            }
        }
        $this->eventually(static fn(): bool => $received === 400, 10.0);
        $grown = memory_get_usage() - $before;

        self::assertSame(1, $broadcaster->count(), 'the stalled client was dropped');
        self::assertLessThanOrEqual(1024 * 1024, $most);
        self::assertLessThan(4 * 1024 * 1024, $grown, '25 MiB sent to each; the server held ' . $grown . ' bytes more');
        self::assertSame(400, $received, 'the reading client got every message');
        $this->eventually(fn(): bool => isset($this->closed[$stalledId]), 10.0);
        self::assertSame(WebSocketCloseCode::POLICY_VIOLATION, $this->closed[$stalledId]->getCode());
        self::assertSame('the client did not keep up', $this->closed[$stalledId]->getReason());
        $reader->close();
        $reading->await();
        self::assertTrue($this->eventually(static fn(): bool => self::held($broadcaster) === 0), 'a closed client leaves by itself');
        $stalled->close();
    }

    public function testADroppedClientIsNoticed(): void
    {
        $this->start(static function (WebSocketClient $client): void {
            while ($client->receive() !== null) {
            }
        }, limits: new WebSocketLimits(heartbeatSeconds: 1, missedPings: 1, closeSeconds: 0.5));

        // A peer that is still connected but answers nothing (a network that went away): the pings go unanswered.
        $silent = $this->rawHandshake();
        $started = microtime(true);
        self::assertTrue($this->eventually(fn(): bool => count($this->closed) === 1, 6.0), 'a silent peer is taken as gone');
        self::assertLessThan(4.5, microtime(true) - $started);
        self::assertFalse(array_values($this->closed)[0]->isByPeer());
        $silent->close();

        // A peer whose connection breaks with no close frame: noticed at once.
        $broken = $this->rawHandshake();
        delay(0.1);
        $broken->close();
        self::assertTrue($this->eventually(fn(): bool => count($this->closed) === 2, 1.0));
        self::assertSame(WebSocketCloseCode::ABNORMAL_CLOSE, array_values($this->closed)[1]->getCode());
    }

    public function testACleanCloseBothWays(): void
    {
        $this->start(static function (WebSocketClient $client): void {
            $message = $client->receive();
            if ($message !== null && $message->buffer() === 'close, please') {
                $client->close(WebSocketCloseCode::NORMAL_CLOSE, 'server done');

                return;
            }
            while ($client->receive() !== null) {
            }
        });
        $connector = new WebSocketConnector();

        $client = $connector->connect($this->url);
        $client->sendText('hello');
        $client->close(WebSocketCloseCode::NORMAL_CLOSE, 'client done');
        self::assertTrue($this->eventually(fn(): bool => count($this->closed) === 1));
        $atServer = array_values($this->closed)[0];
        self::assertSame([WebSocketCloseCode::NORMAL_CLOSE, 'client done', true], [$atServer->getCode(), $atServer->getReason(), $atServer->isByPeer()]);
        self::assertFalse($client->getCloseInfo()->isByPeer());

        $server = $connector->connect($this->url);
        $server->sendText('close, please');
        self::assertNull($server->receive(new TimeoutCancellation(5.0)), 'the stream ends');
        $info = $server->getCloseInfo();
        self::assertSame([WebSocketCloseCode::NORMAL_CLOSE, 'server done', true], [$info->getCode(), $info->getReason(), $info->isByPeer()]);
    }

    public function testOriginsAreChecked(): void
    {
        $this->start(self::echo(...), origins: ['http://localhost:8080']);
        $connector = new WebSocketConnector();

        $connector->connect($this->url)->close(); // a program: no Origin
        $connector->connect($this->url, ['origin' => 'http://localhost:8080'])->close();
        try {
            $connector->connect($this->url, ['origin' => 'https://elsewhere.example']);
            self::fail('a page from another origin got in');
        } catch (NetworkException $error) {
            self::assertStringContainsString('403', $error->getMessage());
        }
    }

    public function testAThrowingHandlerClosesItsConnectionWith1011AndTheServerCarriesOn(): void
    {
        $this->start(static function (WebSocketClient $client): void {
            $message = $client->receive();
            if ($message?->buffer() === 'break') {
                throw new RuntimeException('the handler broke');
            }
            self::echo($client);
        });
        $connector = new WebSocketConnector();

        $broken = $connector->connect($this->url);
        $broken->sendText('break');
        self::assertNull($broken->receive(new TimeoutCancellation(5.0)));
        self::assertSame(WebSocketCloseCode::UNEXPECTED_SERVER_ERROR, $broken->getCloseInfo()->getCode());
        self::assertCount(1, array_filter($this->logs->getRecords(), static fn($r): bool => $r->level === LogLevel::Error));

        $fine = $connector->connect($this->url);
        $fine->sendText('first');
        $fine->sendText('again');
        self::assertSame('again', $fine->receive()?->buffer());
        $fine->close();
    }

    public function testStoppingTheServerClosesConnectionsAsGoingAway(): void
    {
        $this->start(self::echo(...));
        $connection = (new WebSocketConnector())->connect($this->url);
        $connection->sendText('x');
        self::assertSame('x', $connection->receive()?->buffer());

        $this->server?->stop();
        $this->server = null;

        self::assertNull($connection->receive(new TimeoutCancellation(5.0)));
        self::assertSame(WebSocketCloseCode::GOING_AWAY, $connection->getCloseInfo()->getCode());
    }

    public function testAMessageOverTheLimitClosesWith1009(): void
    {
        // 64 KiB: Amp's client sends it in 32 KiB frames, so it is the message limit, not the frame limit, that counts.
        $this->start(self::echo(...), limits: new WebSocketLimits(messageBytes: 64 * 1024));
        $connection = (new WebSocketConnector())->connect($this->url);

        $connection->sendText(str_repeat('a', 64 * 1024));
        self::assertSame(64 * 1024, strlen($connection->receive()?->buffer() ?? ''), 'at the limit');
        try {
            $connection->sendText(str_repeat('a', 64 * 1024 + 1));
        } catch (WebSocketClosedException) {
            // the server closed after the second frame, so writing the third may fail
        }
        self::assertTrue($this->eventually(fn(): bool => count($this->closed) === 1));
        $info = array_values($this->closed)[0];
        // The server closed it with 1009: by this side (Amp marked a close caused by the peer's bad input "by peer", F82).
        self::assertSame([WebSocketCloseCode::MESSAGE_TOO_LARGE, false], [$info->getCode(), $info->isByPeer()]);
        self::assertNull($connection->receive(new TimeoutCancellation(5.0)));
    }

    public function testTheConnectorRefusesWhatItCannotOpen(): void
    {
        $connector = new WebSocketConnector();
        foreach (['http://127.0.0.1:1/', 'not a url', "ws\n://x"] as $url) {
            try {
                $connector->connect($url);
                self::fail("connected to {$url}");
            } catch (NetworkException $error) {
                self::assertStringContainsString('is not a WebSocket address', $error->getMessage());
                self::assertStringNotContainsString("\n", $error->getMessage());
            }
        }

        $listener = (new SocketNetwork())->listen('tcp://127.0.0.1:0');
        $address = $listener->getAddress()->toString();
        $listener->close();
        $started = microtime(true);
        try {
            $connector->connect("ws://{$address}/");
            self::fail('connected to nothing');
        } catch (NetworkException $error) {
            self::assertStringStartsWith("cannot open a WebSocket to \"ws://{$address}/\": ", $error->getMessage());
        }
        self::assertLessThan(PHP_OS_FAMILY === 'Windows' ? 3.0 : 1.0, microtime(true) - $started, 'one attempt'); // Windows retries a refused connection for about 2 s
    }

    public function testAnEndpointIsMountedOnceOnOneServer(): void
    {
        $logger = new Logger('test', [$this->logs]);
        $endpoint = new WebSocketEndpoint($logger, self::echo(...));
        $first = new HttpServer($logger);
        $first->websocket('/ws', $endpoint);
        try {
            $first->websocket('/other', $endpoint);
            self::fail('mounted twice');
        } catch (LogicException $error) {
            self::assertSame('this WebSocket endpoint is mounted already', $error->getMessage());
        }
        $first->expose('127.0.0.1:0');
        $first->start();
        $this->server = $first;

        $second = new HttpServer($logger);
        $second->websocket('/ws', $endpoint);
        $second->expose('127.0.0.1:0');
        try {
            $second->start();
            self::fail('one endpoint on two servers');
        } catch (LogicException $error) {
            self::assertSame('a WebSocket endpoint is mounted on one server only', $error->getMessage());
        }
    }

    public function testItsLimitsAreChecked(): void
    {
        $refused = [
            'messageBytes' => static fn() => new WebSocketLimits(messageBytes: 0),
            'heartbeatSeconds' => static fn() => new WebSocketLimits(heartbeatSeconds: 0),
            'missedPings' => static fn() => new WebSocketLimits(missedPings: 0),
            'bytesPerSecond' => static fn() => new WebSocketLimits(bytesPerSecond: 0),
            'framesPerSecond' => static fn() => new WebSocketLimits(framesPerSecond: 0),
            'closeSeconds' => static fn() => new WebSocketLimits(closeSeconds: 0.0),
            'queueBytes' => static fn() => new Broadcaster(queueBytes: 0),
            'connectTimeout' => static fn() => new WebSocketConnector(connectTimeout: INF),
        ];
        foreach ($refused as $name => $make) {
            try {
                $make();
                self::fail("accepted a bad {$name}");
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString(": {$name} must be", $error->getMessage());
            }
        }
    }

    /**
     * @param Closure(WebSocketClient, Request): void $handler
     * @param list<string> $origins
     */
    private function start(Closure $handler, array $origins = [], WebSocketLimits $limits = new WebSocketLimits()): void
    {
        $logger = new Logger('test', [$this->logs]);
        $endpoint = new WebSocketEndpoint($logger, function (WebSocketClient $client, Request $request) use ($handler): void {
            $this->clients[$client->getId()] = $client;
            $client->onClose(function (int $id, WebSocketCloseInfo $info): void {
                $this->closed[$id] = $info;
            });
            $handler($client, $request);
        }, $origins, $limits);
        $server = new HttpServer($logger);
        $server->websocket('/ws', $endpoint);
        $server->expose('127.0.0.1:0');
        $server->start();
        $this->server = $server;
        $this->url = 'ws://' . $server->addresses()[0] . '/ws';
    }

    private static function echo(WebSocketClient $client): void
    {
        while ($message = $client->receive()) {
            $data = $message->buffer();
            $message->isBinary() ? $client->sendBinary($data) : $client->sendText($data);
        }
    }

    /** How many connections a broadcaster holds, read afresh (PHPStan would carry an earlier assertion forward). */
    private static function held(Broadcaster $broadcaster): int
    {
        return $broadcaster->count();
    }

    /** The server's id for a client connection, found by its port. */
    private function serverId(WebSocketConnection $connection): int
    {
        $port = $connection->getLocalAddress()->toString();
        foreach ($this->clients as $id => $client) {
            if ($client->getRemoteAddress()->toString() === $port) {
                return $id;
            }
        }
        self::fail("no server connection from {$port}");
    }

    /** A handshake over a plain socket, which then answers nothing, not even pings. */
    private function rawHandshake(): Socket
    {
        $socket = (new SocketNetwork())->connect('tcp://' . substr($this->url, 5, (int) strpos($this->url, '/ws') - 5));
        $key = base64_encode(random_bytes(16));
        $socket->write("GET /ws HTTP/1.1\r\nHost: test\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\n\r\n");
        $answer = '';
        while (!str_contains($answer, "\r\n\r\n")) {
            $answer .= $socket->read(new TimeoutCancellation(5.0)) ?? throw new RuntimeException('no handshake answer');
        }
        self::assertStringStartsWith('HTTP/1.1 101 ', $answer);

        return $socket;
    }
}
