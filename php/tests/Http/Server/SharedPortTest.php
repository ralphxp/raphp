<?php

declare(strict_types=1);

namespace Raphp\Tests\Http\Server;

use Psr\Log\NullLogger;

use function Raphp\Async\delay;

use Raphp\Http\Server\ClosureRequestHandler;
use Raphp\Http\Server\Response;
use Raphp\Http\Server\Server;
use Raphp\Network\NetworkException;
use Raphp\Network\SocketNetwork;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Process\WorkerSpec;
use Raphp\Socket\InheritedListener;
use Raphp\Socket\SocketException;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\Platform;
use Raphp\Tests\Support\WorkerFixture;

/** Several servers on one port (plan P10.5a): `SO_REUSEPORT`, and a listening socket inherited by a child process. */
final class SharedPortTest extends AsyncTestCase
{
    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('a listener is not handed to a child on Windows yet: one process serves there');
        }
    }

    /** @var list<Server> */
    private array $servers = [];

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->stop(0.1);
        }
        $this->servers = [];
        parent::tearDown();
    }

    public function testTwoListenersShareAPortWithReusePort(): void
    {
        Platform::requireSystem('Linux', 'SO_REUSEPORT spreading connections between listeners');
        $first = $this->server('first', 'tcp://127.0.0.1:0', reusePort: true);
        $address = $first->getAddresses()[0];
        self::assertInstanceOf(\Raphp\Socket\InternetAddress::class, $address);
        $port = $address->getPort();
        $this->server('second', "tcp://127.0.0.1:{$port}", reusePort: true);

        $answered = [];
        for ($i = 0; $i < 60; $i++) {
            $answered[$this->get("127.0.0.1:{$port}")] = true;
        }

        ksort($answered);
        self::assertSame(['first' => true, 'second' => true], $answered, 'the system spread the connections between both');
    }

    public function testWithoutReusePortTheAddressIsTaken(): void
    {
        $first = $this->server('first', 'tcp://127.0.0.1:0');
        try {
            (new SocketNetwork())->listen('tcp://' . $first->getAddresses()[0]);
            self::fail('two listeners on one address');
        } catch (NetworkException $error) {
            self::assertStringContainsString('cannot listen on', $error->getMessage());
        }
        $this->expectException(NetworkException::class);
        (new SocketNetwork())->listen('unix://' . sys_get_temp_dir() . '/raphp-' . bin2hex(random_bytes(4)) . '.sock', reusePort: true);
    }

    public function testAChildServesOnTheListenerItInherited(): void
    {
        $listener = (new SocketNetwork())->listen('tcp://127.0.0.1:0');
        $address = (string) $listener->getAddress();
        $resource = $listener instanceof \Raphp\Socket\ResourceServerSocket ? $listener->getResource() : null;
        self::assertIsResource($resource);
        $spawner = new ProcessSpawner(new ChannelFactory(), new NullLogger());
        $child = $spawner->spawn(new WorkerSpec('shared', (new SelfCommand())->resolve(WorkerFixture::script('shared-port-server.php')), inherit: [4 => $resource]));
        try {
            // The child serves only once it has started.
            for ($wait = 0; $wait < 1000 && !str_contains($child->output(), 'READY'); $wait++) {
                delay(0.01);
            }
            self::assertStringContainsString('READY', $child->output(), 'the child did not start serving within 10 s: ' . $child->output('stderr'));

            // First the child alone: who wins an accept both wait for is the system's choice, and on a loaded machine
            // the process that made the request won every one of 200 tries (Linux CI, twice).
            self::assertStringStartsWith('child ', $this->get($address), 'the child serves on the listener it inherited');

            $parent = new Server(new NullLogger());
            $parent->adopt($listener);
            $parent->start(new ClosureRequestHandler(static fn(): Response => new Response(200, [], 'parent')));
            $this->servers[] = $parent;

            $seen = [];
            for ($i = 0; $i < 200 && !isset($seen['parent']); $i++) {
                $seen[explode(' ', $this->get($address))[0]] = true;
                delay(0.005);
            }

            self::assertArrayHasKey('parent', $seen, 'and the parent accepts from the same listener');
        } finally {
            $child->stop(2.0);
        }
    }

    public function testWhatIsNotAnInheritedListenerIsRefused(): void
    {
        foreach ([2 => 'standard input, output or error', 99 => 'there is no descriptor 99'] as $descriptor => $why) {
            try {
                InheritedListener::open($descriptor);
                self::fail("took descriptor {$descriptor}");
            } catch (SocketException $error) {
                self::assertStringContainsString($why, $error->getMessage());
            }
        }

        // a connected socket on descriptor 4 of a child: not a listener, and the child says so
        $listener = (new SocketNetwork())->listen('tcp://127.0.0.1:0');
        $connected = (new SocketNetwork())->connect('tcp://' . $listener->getAddress());
        $resource = $connected instanceof \Raphp\Socket\ResourceSocket ? $connected->getResource() : null;
        self::assertIsResource($resource);
        $child = (new ProcessSpawner(new ChannelFactory(), new NullLogger()))->spawn(new WorkerSpec('shared', (new SelfCommand())->resolve(WorkerFixture::script('shared-port-server.php')), inherit: [4 => $resource]));
        $status = $child->waitForExit();
        self::assertNotSame(0, $status->code ?? null);
        self::assertStringContainsString('is not a listening socket', $child->output('stderr'));
        $listener->close();
        $this->expectException(\InvalidArgumentException::class);
        new WorkerSpec('w', ['php'], inherit: [3 => STDIN]);
    }

    private function server(string $name, string $address, bool $reusePort = false): Server
    {
        $server = new Server(new NullLogger());
        $server->expose($address, reusePort: $reusePort);
        $server->start(new ClosureRequestHandler(static fn(): Response => new Response(200, [], $name)));
        $this->servers[] = $server;

        return $server;
    }

    /** One request on a new connection; the body. */
    private function get(string $address): string
    {
        $socket = (new SocketNetwork())->connect("tcp://{$address}");
        $socket->write("GET / HTTP/1.1\r\nHost: a\r\nConnection: close\r\n\r\n");
        $answer = '';
        while (($chunk = $socket->read()) !== null) {
            $answer .= $chunk;
        }

        return substr($answer, (int) strpos($answer, "\r\n\r\n") + 4);
    }
}
