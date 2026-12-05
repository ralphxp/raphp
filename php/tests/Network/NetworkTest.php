<?php

declare(strict_types=1);

namespace Raphp\Tests\Network;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;

use function Raphp\Async\async;

use Raphp\Async\CancelledException;
use Raphp\Async\DeferredCancellation;

use function Raphp\Async\delay;

use Raphp\Async\TimeoutCancellation;
use Raphp\Ipc\Codec\JsonLineCodec;
use Raphp\Ipc\Message\EnvelopeReader;
use Raphp\Ipc\Message\Hello;
use Raphp\Ipc\Protocol;
use Raphp\Network\NetworkException;
use Raphp\Network\SocketNetwork;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Rpc\HandlerRegistry;
use Raphp\Rpc\RpcPeer;
use Raphp\Rpc\RpcPeerOptions;
use Raphp\Socket\Socket;

use function Raphp\Stream\buffer;

use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\Platform;
use Raphp\Tests\Support\WorkerFixture;
use Revolt\EventLoop;

/**
 * Network services (plan P7.1) over loopback and Unix sockets only: round trips, back-pressure, cancellation and
 * timeouts, the addresses it refuses, and that a worker never inherits a socket.
 */
final class NetworkTest extends AsyncTestCase
{
    private SocketNetwork $network;

    private string $folder = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->network = new SocketNetwork();
        $this->folder = sys_get_temp_dir() . '/raphp-net-' . bin2hex(random_bytes(4));
        mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->folder));
        self::assertSame([], $this->loopErrors);
        parent::tearDown();
    }

    public function testATcpRoundTrip(): void
    {
        $listener = $this->network->listen('tcp://127.0.0.1:0');
        $server = async(static function () use ($listener): void {
            $connection = $listener->accept();
            if ($connection !== null) {
                $connection->write('echo: ' . $connection->read());
                $connection->end();
            }
        });

        $client = $this->network->connect('tcp://' . $listener->getAddress());
        $client->write('hello');
        $answer = '';
        while (($chunk = $client->read()) !== null) {
            $answer .= $chunk;
        }
        $server->await();
        $listener->close();

        self::assertSame('echo: hello', $answer);
    }

    public function testTheExclusiveListenerOfWindowsServesLikeAnyOtherAndRefusesAPortInUse(): void
    {
        // F131: how Windows listens on TCP; run here through the same code, the Winsock option aside.
        $exclusive = fn(string $uri): \Raphp\Socket\ResourceServerSocket => new \Raphp\Socket\ResourceServerSocket((fn(string $uri, int $backlog) => $this->exclusiveListener($uri, $backlog))->call($this->network, $uri, 16));
        $listener = $exclusive('tcp://localhost:0'); // a name is resolved first
        $address = (string) $listener->getAddress();
        self::assertMatchesRegularExpression('/\A127\.0\.0\.1:[1-9]\d*\z/', $address);
        $server = async(static function () use ($listener): ?int {
            $connection = $listener->accept();
            self::assertInstanceOf(\Raphp\Socket\ResourceSocket::class, $connection);
            $raw = socket_import_stream($connection->getResource() ?? throw new \LogicException('no resource'));
            $connection->write('echo: ' . $connection->read());
            $connection->end();

            return $raw === false ? null : (int) socket_get_option($raw, SOL_TCP, TCP_NODELAY);
        });

        $client = $this->network->connect("tcp://{$address}");
        $client->write('hello');
        self::assertSame('echo: hello', buffer($client));
        self::assertNotSame(0, $server->await(), 'an accepted connection sends small writes at once (F77)');

        foreach (["tcp://{$address}" => 'cannot listen on', 'tcp://127.0.0.1' => 'it needs a host and a port'] as $uri => $refusal) {
            try {
                $exclusive($uri);
                self::fail("listened on {$uri}");
            } catch (NetworkException $error) {
                self::assertStringContainsString($refusal, $error->getMessage());
            }
        }
        $listener->close();
    }

    public function testAUnixSocketRoundTripAndTheFileIsTheListener(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Unix sockets: Linux and macOS (PHP has no unix:// transport on Windows)');
        }
        $path = "{$this->folder}/s.sock";
        $listener = $this->network->listen("unix://{$path}");
        self::assertSame('socket', filetype($path));
        $server = async(static function () use ($listener): void {
            $connection = $listener->accept();
            $connection?->write(strrev((string) $connection->read()));
            $connection?->end();
        });

        $client = $this->network->connect("unix://{$path}");
        $client->write('abc');
        self::assertSame('cba', $client->read());
        $server->await();
        $listener->close();
    }

    public function testUdpDatagramsGoBothWays(): void
    {
        $a = $this->network->bindUdp('udp://127.0.0.1:0');
        $b = $this->network->bindUdp('udp://127.0.0.1:0');

        $a->send($b->getAddress(), 'ping');
        $received = $b->receive();
        self::assertNotNull($received);
        [$from, $payload] = $received;
        $b->send($from, 'pong');
        $back = $a->receive();

        self::assertSame('ping', $payload);
        self::assertSame((string) $a->getAddress(), (string) $from);
        self::assertSame('pong', $back[1] ?? null);
        $a->close();
        $b->close();
    }

    #[Group('timing')] // F128: on a runner with coarse timers this measures the runner
    public function testSixteenMegabytesWithBackPressureWhileTheLoopKeepsTicking(): void
    {
        $payload = random_bytes(16 * 1024 * 1024);
        $listener = $this->network->listen('tcp://127.0.0.1:0');
        $ticks = 0;
        $timer = EventLoop::repeat(0.005, static function () use (&$ticks): void {
            ++$ticks;
        });
        $server = async(static function () use ($listener): string {
            $connection = $listener->accept();
            $received = '';
            while ($connection !== null && ($chunk = $connection->read()) !== null) {
                $received .= $chunk;
                if (strlen($received) % (1024 * 1024) < 8192) {
                    delay(0.001); // a slow reader: the writer has to wait
                }
            }

            return md5($received);
        });

        $client = $this->network->connect('tcp://' . $listener->getAddress());
        $client->write($payload);
        $client->end();
        $sum = $server->await();
        EventLoop::cancel($timer);
        $listener->close();

        self::assertSame(md5($payload), $sum, 'every byte arrived, in order');
        self::assertGreaterThan(5, $ticks, 'the loop kept ticking while 16 MiB went through');
    }

    public function testACancelledConnectAndATimedOutRead(): void
    {
        $cancelled = new DeferredCancellation();
        $cancelled->cancel();
        try {
            $this->network->connect('tcp://127.0.0.1:9', cancellation: $cancelled->getCancellation());
            self::fail('expected the connect to be cancelled');
        } catch (CancelledException) {
        }

        $listener = $this->network->listen('tcp://127.0.0.1:0');
        $server = async(static fn(): ?Socket => $listener->accept()); // accepts and never writes
        $client = $this->network->connect('tcp://' . $listener->getAddress());
        try {
            $client->read(new TimeoutCancellation(0.05));
            self::fail('expected the read to time out');
        } catch (CancelledException) {
        }
        $client->close();
        $accepted = $server->await();
        if ($accepted instanceof Socket) {
            $accepted->close();
        }
        $listener->close();
    }

    public function testAClosedListenerFreesItsPortAndAConnectionToNothingIsANetworkException(): void
    {
        $first = $this->network->listen('tcp://127.0.0.1:0');
        $address = (string) $first->getAddress();
        $first->close();

        $again = $this->network->listen("tcp://{$address}");
        self::assertSame($address, (string) $again->getAddress(), 'the same port, free again');
        $again->close();

        if (PHP_OS_FAMILY !== 'Windows') { // no Unix sockets there
            try {
                $this->network->connect("unix://{$this->folder}/nobody.sock");
                self::fail('expected a refusal');
            } catch (NetworkException $error) {
                self::assertStringContainsString("cannot connect to \"unix://{$this->folder}/nobody.sock\"", $error->getMessage());
            }
        }

        try {
            $this->network->listen("tcp://{$address}") ->close();
            $busy = $this->network->listen("tcp://{$address}");
            $this->network->listen("tcp://{$address}");
            $busy->close();
            self::fail('expected the port to be in use');
        } catch (NetworkException $error) {
            self::assertStringContainsString('cannot listen on', $error->getMessage());
        }
    }

    /**
     * @return iterable<string, array{\Closure(SocketNetwork): mixed, string}>
     */
    public static function refused(): iterable
    {
        yield 'no scheme' => [static fn(SocketNetwork $n) => $n->connect('127.0.0.1:80'), 'is not an address here: it starts with tcp://, unix://'];
        yield 'http is not a socket' => [static fn(SocketNetwork $n) => $n->connect('http://example.com:80'), 'is not an address here'];
        yield 'tls comes later' => [static fn(SocketNetwork $n) => $n->connect('tls://example.com:443'), 'is not an address here'];
        yield 'udp for a stream' => [static fn(SocketNetwork $n) => $n->listen('udp://127.0.0.1:0'), 'is not an address here'];
        yield 'tcp for datagrams' => [static fn(SocketNetwork $n) => $n->bindUdp('tcp://127.0.0.1:0'), 'is not an address here: it starts with udp://'];
        yield 'no port' => [static fn(SocketNetwork $n) => $n->connect('tcp://localhost'), 'needs a host and a port'];
        yield 'port too big' => [static fn(SocketNetwork $n) => $n->listen('tcp://127.0.0.1:70000'), 'needs a host and a port'];
        yield 'a path in a tcp address' => [static fn(SocketNetwork $n) => $n->connect('tcp://host:80/x'), 'needs a host and a port'];
        yield 'a relative unix path' => [static fn(SocketNetwork $n) => $n->connect('unix://relative.sock'), 'needs an absolute path'];
        yield 'a unix path too long' => [static fn(SocketNetwork $n) => $n->listen('unix:///' . str_repeat('a', 120)), 'needs an absolute path of at most 107 bytes'];
        yield 'a zero timeout' => [static fn(SocketNetwork $n) => $n->connect('tcp://127.0.0.1:9', 0.0), 'a connect timeout must be a positive number'];
        yield 'a zero backlog' => [static fn(SocketNetwork $n) => $n->listen('tcp://127.0.0.1:0', 0), 'a backlog is at least 1'];
        yield 'a control character is shown escaped' => [static fn(SocketNetwork $n) => $n->connect("tcp://a\nb:1"), '"tcp://a\nb:1" needs a host and a port'];
    }

    /**
     * @param \Closure(SocketNetwork): mixed $call
     */
    #[DataProvider('refused')]
    public function testAddressesThatAreNotForThisCallAreRefusedBeforeAnythingIsTried(\Closure $call, string $message): void
    {
        try {
            $call($this->network);
            self::fail("expected a refusal: {$message}");
        } catch (NetworkException $error) {
            self::assertStringContainsString($message, $error->getMessage());
        }
    }

    public function testAUnixPathMayBeExactly107Bytes(): void
    {
        $longest = '/' . str_repeat('p', 106); // with the terminating zero, the 108 bytes of sun_path

        try {
            $this->network->connect("unix://{$longest}");
            self::fail('nothing listens there');
        } catch (NetworkException $error) {
            self::assertStringContainsString('cannot connect to', $error->getMessage(), 'past the check, refused only by the system');
        }
        try {
            $this->network->connect("unix://{$longest}x");
            self::fail('108 bytes are one too many');
        } catch (NetworkException $error) {
            self::assertStringContainsString('needs an absolute path of at most 107 bytes', $error->getMessage());
        }
    }

    /** D51 for sockets: a worker started while a listener and a connection are open has only its own descriptors. */
    #[Group('slow')]
    public function testAWorkerStartedWhileSocketsAreOpenDoesNotInheritThem(): void
    {
        Platform::requireProc();
        $listener = $this->network->listen('tcp://127.0.0.1:0');
        $unix = $this->network->listen("unix://{$this->folder}/w.sock");
        $accepted = async(static fn(): ?Socket => $listener->accept());
        $client = $this->network->connect('tcp://' . $listener->getAddress());
        $server = $accepted->await();

        // The master's own sockets now: the listeners and both ends of the connection.
        $links = [];
        $entries = scandir('/proc/self/fd');
        foreach (is_array($entries) ? $entries : [] as $fd) {
            $links[] = (string) @readlink("/proc/self/fd/{$fd}");
        }
        $mine = self::socketInodes($links);

        $handle = (new ProcessSpawner(new ChannelFactory(), new NullLogger()))->spawn(WorkerFixture::spec('net'));
        $peer = new RpcPeer($handle->transport, new JsonLineCodec(), new EnvelopeReader(), new NullLogger(), new HandlerRegistry(), options: new RpcPeerOptions(), hello: new Hello(Protocol::VERSION, 'master', 'test', Platform::pid()));
        try {
            $peer->start();
            $peer->awaitHandshake(new TimeoutCancellation(10.0));
            $descriptors = $peer->call('fds', [], 10.0);
        } finally {
            $peer->close();
            $handle->kill();
            $handle->waitForExit(new TimeoutCancellation(3.0));
            $handle->close();
            $client->close();
            if ($server instanceof Socket) {
                $server->close();
            }
            $listener->close();
            $unix->close();
        }

        self::assertIsArray($descriptors);
        $targets = [];
        foreach ($descriptors as $fd => $target) {
            $targets[(int) $fd] = is_string($target) ? $target : '';
        }
        $theirs = self::socketInodes(array_values($targets));
        $found = preg_match('/^socket:\[(\d+)]$/', $targets[3] ?? '', $channel);
        self::assertSame(1, $found, 'descriptor 3 is its channel');
        self::assertSame([$channel[1]], array_values(array_unique($theirs)), 'every socket the worker holds is its own channel: ' . json_encode($targets));
        self::assertSame([], array_values(array_intersect($theirs, $mine)), 'none of the master\'s sockets reached it');
        self::assertGreaterThanOrEqual(4, count($mine), 'the master did hold its listeners and connection');
    }

    /**
     * The socket inodes among descriptors' link targets (`socket:[123]`).
     *
     * @param list<string> $targets
     *
     * @return list<string>
     */
    private static function socketInodes(array $targets): array
    {
        $inodes = [];
        foreach ($targets as $target) {
            if (preg_match('/^socket:\[(\d+)]$/', $target, $match) === 1) {
                $inodes[] = $match[1];
            }
        }

        return $inodes;
    }
}
