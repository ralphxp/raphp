<?php

declare(strict_types=1);

namespace Raphp\Tests\Socket;

use function Raphp\Async\async;

use Raphp\Async\CancelledException;
use Raphp\Async\DeferredCancellation;

use function Raphp\Async\delay;

use Raphp\Network\SelfSignedCertificate;
use Raphp\Network\SocketNetwork;
use Raphp\Network\Tls;
use Raphp\Socket\Certificate;
use Raphp\Socket\ClientTlsContext;
use Raphp\Socket\InternetAddress;
use Raphp\Socket\PendingAcceptError;
use Raphp\Socket\ServerTlsContext;
use Raphp\Socket\Socket;
use Raphp\Socket\TlsException;
use Raphp\Socket\TlsVersion;
use Raphp\Socket\UnixAddress;
use Raphp\Tests\Support\AsyncTestCase;
use Revolt\EventLoop;

/** Raphp's own sockets and TLS (plan P10.3b): what the network tests do not already cover. */
final class SocketTest extends AsyncTestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/raphp-socket-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        $files = glob($this->directory . '/*');
        foreach ($files === false ? [] : $files as $file) {
            unlink($file);
        }
        @rmdir($this->directory);
        parent::tearDown();
    }

    public function testAddresses(): void
    {
        self::assertSame('192.0.2.1:80', InternetAddress::fromString('192.0.2.1:80')->toString());
        $v6 = InternetAddress::fromString('[2001:db8::1]:443');
        self::assertSame('2001:db8::1', $v6->getAddress());
        self::assertSame(443, $v6->getPort());
        self::assertSame('[2001:db8::1]:443', (string) $v6);
        self::assertSame('[::1]:8080', (string) InternetAddress::fromString('::1:8080'), 'as PHP writes it, without brackets');
        self::assertSame('/run/app.sock', (string) new UnixAddress('/run/app.sock'));
        foreach (['localhost:80', '192.0.2.1', '192.0.2.1:x', '192.0.2.1:70000'] as $bad) {
            try {
                InternetAddress::fromString($bad);
                self::fail("took {$bad}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheContextsGiveTheStreamOptions(): void
    {
        $client = (new ClientTlsContext('example.org'))->withCaFile('/ca.pem')->withApplicationLayerProtocols(['h2', 'http/1.1'])->withMinimumVersion(TlsVersion::V1_3);
        $options = $client->toStreamOptions();
        self::assertSame('example.org', $options['peer_name']);
        self::assertTrue($options['verify_peer']);
        self::assertTrue($options['SNI_enabled']);
        self::assertSame('/ca.pem', $options['cafile']);
        self::assertSame('h2,http/1.1', $options['alpn_protocols']);
        self::assertSame(STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT, $options['crypto_method']);
        self::assertSame(STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT, (new ClientTlsContext())->toStreamOptions()['crypto_method'], 'TLS 1.2 and newer by default');
        self::assertFalse((new ClientTlsContext('192.0.2.1'))->toStreamOptions()['SNI_enabled'], 'no SNI for an IP address');
        self::assertFalse($client->withoutPeerVerification()->toStreamOptions()['verify_peer']);
        self::assertTrue($client->toStreamOptions()['verify_peer'], 'with...() changes a copy');

        $server = (new ServerTlsContext())->withDefaultCertificate(new Certificate('/a.pem', '/a.key', 'secret'))
            ->withCertificates(['b.example' => new Certificate('/b.pem')]);
        $options = $server->toStreamOptions();
        self::assertSame('/a.pem', $options['local_cert']);
        self::assertSame('/a.key', $options['local_pk']);
        self::assertSame('secret', $options['passphrase']);
        self::assertSame(['b.example' => ['local_cert' => '/b.pem', 'local_pk' => '/b.pem']], $options['SNI_server_certs']);
        self::assertSame(STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER, $options['crypto_method']);
    }

    public function testAlpnAndALargeTlsTransferReadInSmallChunks(): void
    {
        $certificate = SelfSignedCertificate::create($this->directory);
        $network = new SocketNetwork();
        $listener = $network->listen('tcp://127.0.0.1:0', tls: Tls::server($certificate->getCertFile(), $certificate->getKeyFile())->withApplicationLayerProtocols(['h2', 'http/1.1']));
        $payload = random_bytes(4 << 20);
        $served = async(static function () use ($listener): array {
            $socket = $listener->accept() ?? throw new \RuntimeException('no connection');
            $socket->setupTls();
            $received = '';
            // small reads: TLS records are up to 16 KiB, so most of each one waits inside OpenSSL, not in the socket
            while (($chunk = $socket->read(limit: 1000)) !== null) {
                $received .= $chunk;
            }

            return [$socket->getTlsInfo(), $received];
        });

        $client = $network->connect('tcp://' . $listener->getAddress(), timeout: 5, tls: Tls::client($certificate->getCertFile())->withPeerName('localhost')->withApplicationLayerProtocols(['http/1.1', 'h2']));
        $client->write($payload);
        $client->end();
        [$info, $received] = $served->await();
        $listener->close();

        self::assertSame(md5($payload), md5($received), 'every byte, though each read took at most 1,000');
        self::assertNotNull($info);
        self::assertSame('h2', $info->getApplicationLayerProtocol(), 'the server\'s preference wins');
        self::assertSame('h2', $client->getTlsInfo()?->getApplicationLayerProtocol());
        self::assertStringStartsWith('TLSv1.', $info->getVersion());
        self::assertGreaterThan(0, $info->getCipherBits());
    }

    public function testAWakeWithNothingToReadKeepsTheReaderWaiting(): void
    {
        // After a TLS 1.3 handshake the server sends session tickets: the client's socket becomes readable, yet they
        // hold no data for the reader. Its read must go on waiting, not return an empty chunk.
        $certificate = SelfSignedCertificate::create($this->directory);
        $network = new SocketNetwork();
        $listener = $network->listen('tcp://127.0.0.1:0', tls: Tls::server($certificate->getCertFile(), $certificate->getKeyFile())->withMinimumVersion(TlsVersion::V1_3));
        $served = async(static function () use ($listener): void {
            $socket = $listener->accept() ?? throw new \RuntimeException('no connection');
            $socket->setupTls();
            delay(0.05);
            $socket->write('data');
        });
        $client = $network->connect('tcp://' . $listener->getAddress(), tls: Tls::client($certificate->getCertFile())->withPeerName('localhost'));

        self::assertSame('TLSv1.3', $client->getTlsInfo()?->getVersion());
        self::assertSame('data', $client->read());
        $served->await();
        $listener->close();
    }

    public function testAHandshakeWithAPlainClientFailsAndTheListenerGoesOn(): void
    {
        $certificate = SelfSignedCertificate::create($this->directory);
        $network = new SocketNetwork();
        $listener = $network->listen('tcp://127.0.0.1:0', tls: Tls::server($certificate->getCertFile(), $certificate->getKeyFile()));
        $failed = async(static function () use ($listener): \Throwable {
            $socket = $listener->accept() ?? throw new \RuntimeException('no connection');
            try {
                $socket->setupTls();
            } catch (TlsException $exception) {
                return $exception;
            }

            throw new \RuntimeException('the handshake succeeded');
        });

        $plain = $network->connect('tcp://' . $listener->getAddress());
        $plain->write("GET / HTTP/1.1\r\n\r\n");
        self::assertStringContainsString('TLS handshake', $failed->await()->getMessage());

        $next = async(static fn(): ?Socket => $listener->accept());
        $network->connect('tcp://' . $listener->getAddress())->close();
        self::assertNotNull($next->await(), 'the next connection is still accepted');
        $listener->close();
    }

    public function testClosingASocketDuringItsHandshakeLeavesNoWatcherBehind(): void
    {
        // F113: the handshake's wait for the other side stayed on the event loop after the socket was closed, and the
        // next turn of the loop failed on the closed resource ("not a valid stream resource").
        $certificate = SelfSignedCertificate::create($this->directory);
        $network = new SocketNetwork();
        $listener = $network->listen('tcp://127.0.0.1:0', tls: Tls::server($certificate->getCertFile(), $certificate->getKeyFile()));
        $before = EventLoop::getIdentifiers();
        $handshake = async(static function () use ($listener): \Throwable {
            $socket = $listener->accept() ?? throw new \RuntimeException('no connection');
            EventLoop::delay(0.02, static fn() => $socket->close());
            try {
                $socket->setupTls(); // the client below never starts its handshake
            } catch (\Throwable $error) {
                return $error;
            }

            throw new \RuntimeException('the handshake finished');
        });
        $silent = $network->connect('tcp://' . $listener->getAddress());

        $error = $handshake->await();

        self::assertInstanceOf(TlsException::class, $error);
        self::assertSame('the socket was closed during the TLS handshake', $error->getMessage());
        delay(0.01); // a turn of the loop: a watcher on the closed resource would fail it here
        $listener->close();
        $silent->close();
        self::assertSame([], array_values(array_filter(array_diff(EventLoop::getIdentifiers(), $before), static fn(string $id): bool => EventLoop::isEnabled($id))));
    }

    public function testASocketWithoutTlsRefusesSetupTls(): void
    {
        $listener = (new SocketNetwork())->listen('tcp://127.0.0.1:0');
        $socket = (new SocketNetwork())->connect('tcp://' . $listener->getAddress());
        $this->expectException(TlsException::class);
        $socket->setupTls();
    }

    public function testAcceptWaitingTakesOnlyWhatIsQueued(): void
    {
        $listener = (new SocketNetwork())->listen('tcp://127.0.0.1:0');
        self::assertInstanceOf(\Raphp\Socket\ResourceServerSocket::class, $listener);
        self::assertNull($listener->acceptWaiting(), 'nobody waits: null, at once');
        $client = stream_socket_client('tcp://' . $listener->getAddress(), $code, $message, 5.0);
        self::assertIsResource($client, $message ?? '');
        $accepted = null;
        for ($i = 0; $i < 100 && $accepted === null; $i++) {
            $accepted = $listener->acceptWaiting();   // the handshake ends in the system, a moment later
            usleep(1000);
        }
        self::assertNotNull($accepted);
        self::assertNull($listener->acceptWaiting());
        $listener->close();
        self::assertNull($listener->acceptWaiting(), 'closed: null');
        fclose($client);
        $accepted->close();
    }

    public function testAcceptWaitsOneAtATimeAndEndsOnCloseOrCancellation(): void
    {
        $listener = (new SocketNetwork())->listen('tcp://127.0.0.1:0');
        $first = async(static fn(): ?Socket => $listener->accept());
        delay(0.01);
        try {
            $listener->accept();
            self::fail('a second accept() was let in');
        } catch (PendingAcceptError) {
        }
        $listener->close();
        self::assertNull($first->await(), 'closing ends the waiting accept() with null');
        self::assertNull($listener->accept(), 'and every later one');

        $other = (new SocketNetwork())->listen('tcp://127.0.0.1:0');
        $cancel = new DeferredCancellation();
        EventLoop::delay(0.01, static fn() => $cancel->cancel());
        try {
            $other->accept($cancel->getCancellation());
            self::fail('not cancelled');
        } catch (CancelledException) {
        }
        $next = async(static fn(): ?Socket => $other->accept());
        (new SocketNetwork())->connect('tcp://' . $other->getAddress())->close();
        self::assertNotNull($next->await(), 'accept() works again after a cancelled one');
        $other->close();
    }

    public function testClosingAUdpSocketEndsItsWaitingReceive(): void
    {
        $udp = (new SocketNetwork())->bindUdp('udp://127.0.0.1:0');
        $waiting = async(static fn(): ?array => $udp->receive());
        delay(0.01);

        $udp->close();

        self::assertNull($waiting->await());
        self::assertTrue($udp->isClosed());
    }

    public function testUdpRefusesAnOversizedDatagramAndASecondReceiver(): void
    {
        $udp = (new SocketNetwork())->bindUdp('udp://127.0.0.1:0');
        try {
            $udp->send($udp->getAddress(), str_repeat('x', 70_000));
            self::fail('a datagram over 64 KiB was taken');
        } catch (\Raphp\Socket\SocketException $exception) {
            self::assertStringContainsString('cannot send a datagram of 70000 bytes', $exception->getMessage());
        }
        $first = async(static fn(): ?array => $udp->receive());
        delay(0.01);
        try {
            $udp->receive();
            self::fail('a second receive() was let in');
        } catch (PendingAcceptError) {
        }
        $udp->close();
        self::assertNull($first->await());
    }

    public function testTcpConnectionsSendSmallWritesAtOnce(): void
    {
        // TCP_NODELAY on both ends: without it a small write can wait about 40 ms for the peer's delayed ACK (F77).
        $listener = (new SocketNetwork())->listen('tcp://127.0.0.1:0');
        $accepted = async(static fn(): ?Socket => $listener->accept());
        $client = (new SocketNetwork())->connect('tcp://' . $listener->getAddress());
        $server = $accepted->await();
        foreach (['the connecting side' => $client, 'the accepting side' => $server] as $side => $socket) {
            self::assertInstanceOf(\Raphp\Socket\ResourceSocket::class, $socket);
            $resource = $socket->getResource();
            self::assertIsResource($resource);
            $raw = socket_import_stream($resource);
            self::assertInstanceOf(\Socket::class, $raw);
            self::assertNotSame(0, socket_get_option($raw, SOL_TCP, TCP_NODELAY), $side); // on: 1 on Linux, 4 on macOS
        }
        $listener->close();
    }

    public function testAServerThatHangsUpDuringTheHandshakeFailsTheConnectAtOnce(): void
    {
        $certificate = SelfSignedCertificate::create($this->directory);
        $network = new SocketNetwork();
        $listener = $network->listen('tcp://127.0.0.1:0');
        async(static function () use ($listener): void {
            $socket = $listener->accept();
            delay(0.02); // the client hello has arrived
            $socket?->close();
        });
        $started = hrtime(true);

        try {
            $network->connect('tcp://' . $listener->getAddress(), timeout: 3, tls: Tls::client($certificate->getCertFile())->withPeerName('localhost'));
            self::fail('connected');
        } catch (\Raphp\Network\NetworkException $exception) {
            self::assertStringContainsString('the TLS handshake failed', $exception->getMessage());
        }
        self::assertLessThan(1.0, (hrtime(true) - $started) / 1e9, 'not after the whole timeout');
        $listener->close();
    }

    public function testAddressesOfAConnection(): void
    {
        $listener = (new SocketNetwork())->listen('tcp://127.0.0.1:0');
        $accepted = async(static fn(): ?Socket => $listener->accept());
        $client = (new SocketNetwork())->connect('tcp://' . $listener->getAddress());
        $server = $accepted->await();
        self::assertNotNull($server);

        self::assertSame((string) $listener->getAddress(), (string) $client->getRemoteAddress());
        self::assertSame((string) $client->getLocalAddress(), (string) $server->getRemoteAddress());
        $listener->close();
    }
}
