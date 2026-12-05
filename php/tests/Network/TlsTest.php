<?php

declare(strict_types=1);

namespace Raphp\Tests\Network;

use InvalidArgumentException;
use Psr\Log\NullLogger;

use function Raphp\Async\async;

use Raphp\Async\CancelledException;
use Raphp\Async\DeferredCancellation;

use function Raphp\Async\delay;

use Raphp\Http\Client\Request as ClientRequest;
use Raphp\Http\HttpClient;
use Raphp\Http\HttpClientException;
use Raphp\Http\HttpServer;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Network\NetworkException;
use Raphp\Network\SelfSignedCertificate;
use Raphp\Network\SocketNetwork;
use Raphp\Network\Tls;
use Raphp\Socket\Certificate;
use Raphp\Socket\ServerSocket;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\WebSocket\WebSocketClient;
use Raphp\WebSocket\WebSocketConnector;
use Raphp\WebSocket\WebSocketEndpoint;

/**
 * TLS for the servers and clients (plan P8.1), with certificates made by {@see SelfSignedCertificate}: HTTPS and
 * `wss://` round trips, a raw TLS stream, what a client refuses (an untrusted certificate, a wrong name, a silent
 * handshake), and the checks made when a context is built.
 */
final class TlsTest extends AsyncTestCase
{
    private string $directory = '';

    private ?HttpServer $server = null;

    private ?ServerSocket $listener = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/raphp-tls-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o700);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->listener?->close();
        self::remove($this->directory);
        self::assertSame([], $this->loopErrors);
        parent::tearDown();
    }

    public function testAnHttpsRoundTripByNameAndByAddress(): void
    {
        $certificate = SelfSignedCertificate::create($this->directory);
        $port = $this->serve($certificate);
        $client = new HttpClient(tls: Tls::client($certificate->getCertFile()));

        foreach (['localhost', '127.0.0.1'] as $host) {
            $response = $client->request(new ClientRequest("https://{$host}:{$port}/hello", 'POST', 'over TLS'));
            self::assertSame(200, $response->getStatus());
            self::assertSame('hello over TLS', $response->getBody()->buffer(), $host);
        }
    }

    public function testAClientRefusesAServerItDoesNotTrust(): void
    {
        $port = $this->serve(SelfSignedCertificate::create($this->directory));
        mkdir($this->directory . '/other');
        $other = SelfSignedCertificate::create($this->directory . '/other');

        foreach ([new HttpClient(), new HttpClient(tls: Tls::client($other->getCertFile()))] as $client) {
            try {
                $client->request(new ClientRequest("https://localhost:{$port}/hello"));
                self::fail('an untrusted certificate was accepted');
            } catch (HttpClientException $refused) {
                self::assertStringContainsString("GET \"https://localhost:{$port}/hello\"", $refused->getMessage());
                self::assertMatchesRegularExpression('/certificate verify failed|TLS/i', self::chain($refused));
            }
        }
    }

    public function testAClientRefusesACertificateForAnotherName(): void
    {
        $certificate = SelfSignedCertificate::create($this->directory, ['app.internal']);
        $port = $this->serve($certificate);

        $this->expectException(HttpClientException::class);
        (new HttpClient(tls: Tls::client($certificate->getCertFile())))->request(new ClientRequest("https://127.0.0.1:{$port}/hello"));
    }

    public function testAWebSocketOverTls(): void
    {
        $certificate = SelfSignedCertificate::create($this->directory);
        $this->server = new HttpServer(new NullLogger());
        $this->server->websocket('/echo', new WebSocketEndpoint(new NullLogger(), static function (WebSocketClient $client): void {
            while (($message = $client->receive()) !== null) {
                $client->sendText('echo ' . $message->buffer());
            }
        }));
        $this->server->expose('127.0.0.1:0', Tls::server($certificate->getCertFile(), $certificate->getKeyFile()));
        $this->server->start();
        $port = self::port($this->server);

        $connection = (new WebSocketConnector(tls: Tls::client($certificate->getCertFile())))->connect("wss://localhost:{$port}/echo");
        $connection->sendText('secret');
        self::assertSame('echo secret', $connection->receive()?->buffer());
        $connection->close();
    }

    public function testARawTlsStreamThroughNetwork(): void
    {
        $certificate = SelfSignedCertificate::create($this->directory);
        $network = new SocketNetwork();
        $this->listener = $network->listen('tcp://127.0.0.1:0', tls: Tls::server($certificate->getCertFile(), $certificate->getKeyFile()));
        $address = (string) $this->listener->getAddress();
        $listener = $this->listener;
        $served = async(static function () use ($listener): string {
            $socket = $listener->accept() ?? throw new \RuntimeException('no connection');
            $socket->setupTls();
            $received = '';
            while (($chunk = $socket->read()) !== null) {
                $received .= $chunk;
            }
            $socket->write(strrev($received));
            $socket->end();

            return $received;
        });

        $socket = $network->connect('tcp://' . $address, tls: Tls::client($certificate->getCertFile())->withPeerName('localhost'));
        self::assertNotNull($socket->getTlsInfo(), 'the handshake is done when connect() returns');
        $payload = random_bytes(256 * 1024);
        $socket->write($payload);
        $socket->end();
        $answer = '';
        while (($chunk = $socket->read()) !== null) {
            $answer .= $chunk;
        }
        self::assertSame($payload, $served->await());
        self::assertSame(strrev($payload), $answer);
    }

    public function testTheNameVerifiedIsTheHostOfTheAddress(): void
    {
        // Only the name: Amp resolves localhost and connects to 127.0.0.1, so without the name taken from the address
        // OpenSSL would check 127.0.0.1, which this certificate does not have.
        $certificate = SelfSignedCertificate::create($this->directory, ['localhost']);
        $network = new SocketNetwork();
        $this->listener = $network->listen('tcp://127.0.0.1:0', tls: Tls::server($certificate->getCertFile(), $certificate->getKeyFile()));
        $listener = $this->listener;
        async(static function () use ($listener): void {
            while ($socket = $listener->accept()) {
                try {
                    $socket->setupTls();
                    $socket->write('ok');
                    $socket->end();
                } catch (\Throwable) {
                    $socket->close();
                }
            }
        });
        $port = $listener->getAddress()->toString();
        $port = substr($port, (int) strrpos($port, ':') + 1);

        $socket = $network->connect("tcp://localhost:{$port}", tls: Tls::client($certificate->getCertFile()));
        self::assertSame('ok', $socket->read());

        try {
            $network->connect("tcp://127.0.0.1:{$port}", tls: Tls::client($certificate->getCertFile()));
            self::fail('a certificate without 127.0.0.1 was taken for it');
        } catch (NetworkException $refused) {
            self::assertStringContainsString('the TLS handshake failed', $refused->getMessage());
        }
    }

    public function testAnIpv6AddressIsVerifiedWithoutItsBrackets(): void
    {
        $certificate = SelfSignedCertificate::create($this->directory);   // localhost, 127.0.0.1 and ::1
        $network = new SocketNetwork();
        try {
            $this->listener = $network->listen('tcp://[::1]:0', tls: Tls::server($certificate->getCertFile(), $certificate->getKeyFile()));
        } catch (NetworkException) {
            self::markTestSkipped('no IPv6 loopback here');
        }
        $listener = $this->listener;
        async(static function () use ($listener): void {
            $socket = $listener->accept();
            $socket?->setupTls();
            $socket?->write('over ::1');
            $socket?->end();
        });
        $address = $listener->getAddress()->toString();

        $socket = $network->connect('tcp://' . $address, tls: Tls::client($certificate->getCertFile()));
        self::assertSame('over ::1', $socket->read());
    }

    public function testATlsHandshakeThatNeverEndsIsBoundByTheConnectTimeout(): void
    {
        $certificate = SelfSignedCertificate::create($this->directory);
        $network = new SocketNetwork();
        $this->listener = $network->listen('tcp://127.0.0.1:0');   // accepts, never speaks TLS
        $listener = $this->listener;
        $held = [];
        async(static function () use ($listener, &$held): void {
            while ($socket = $listener->accept()) {
                $held[] = $socket;
            }
        });

        $started = hrtime(true);
        try {
            $network->connect('tcp://' . $listener->getAddress(), 0.3, tls: Tls::client($certificate->getCertFile()));
            self::fail('a silent peer completed a handshake');
        } catch (NetworkException $timedOut) {
            self::assertStringContainsString('the TLS handshake took longer than 0.3 s', $timedOut->getMessage());
        }
        $elapsed = (hrtime(true) - $started) / 1e9;
        self::assertGreaterThan(0.25, $elapsed);
        self::assertLessThan(1.0, $elapsed);

        $cancellation = new DeferredCancellation();
        async(static function () use ($cancellation): void {
            delay(0.05);
            $cancellation->cancel();
        });
        $this->expectException(CancelledException::class);
        $network->connect('tcp://' . $listener->getAddress(), 5.0, $cancellation->getCancellation(), Tls::client($certificate->getCertFile()));
    }

    public function testAServerContextChecksItsFiles(): void
    {
        $certificate = SelfSignedCertificate::create($this->directory);
        mkdir($this->directory . '/other');
        $other = SelfSignedCertificate::create($this->directory . '/other');
        file_put_contents($this->directory . '/both.pem', file_get_contents($certificate->getCertFile()) . file_get_contents($certificate->getKeyFile()));
        file_put_contents($this->directory . '/garbage.pem', 'not a certificate');

        self::assertSame($this->directory . '/both.pem', Tls::server($this->directory . '/both.pem')->getDefaultCertificate()?->getKeyFile(), 'the key may be in the certificate file');
        $cases = [
            'cannot be read' => [$this->directory . '/missing.pem', null],
            'is not a PEM certificate' => [$this->directory . '/garbage.pem', null],
            'is not a PEM private key' => [$certificate->getCertFile(), $this->directory . '/garbage.pem'],
            'does not belong to the certificate' => [$certificate->getCertFile(), $other->getKeyFile()],
        ];
        foreach ($cases as $expected => [$certificateFile, $keyFile]) {
            try {
                Tls::server($certificateFile, $keyFile);
                self::fail("accepted: {$expected}");
            } catch (NetworkException $refused) {
                self::assertStringContainsString($expected, $refused->getMessage());
            }
        }
        self::assertFalse(openssl_error_string(), "OpenSSL's error queue is left empty");

        try {
            Tls::client($this->directory . '/missing.pem');
            self::fail('a missing CA file was taken');
        } catch (NetworkException $refused) {
            self::assertSame('the TLS CA file "' . $this->directory . '/missing.pem" cannot be read (missing, empty or not readable)', $refused->getMessage());
        }
    }

    public function testTheSystemAuthoritiesAreFoundWhereTheDistributionKeepsThem(): void
    {
        $previous = getenv('SSL_CERT_FILE');
        try {
            putenv('SSL_CERT_FILE=' . __FILE__);
            self::assertSame(__FILE__, Tls::systemCaFile(), 'SSL_CERT_FILE comes first');
            self::assertSame(__FILE__, Tls::client()->getCaFile());

            putenv('SSL_CERT_FILE=/nonexistent/bundle.pem');
            $expected = null;
            foreach (Tls::CA_BUNDLES as $bundle) {
                if (is_file($bundle) && is_readable($bundle)) {
                    $expected = $bundle;
                    break;
                }
            }
            self::assertSame($expected, Tls::systemCaFile(), 'a missing SSL_CERT_FILE is passed over');
            putenv('SSL_CERT_FILE');
            self::assertSame($expected, Tls::systemCaFile());
        } finally {
            putenv($previous === false ? 'SSL_CERT_FILE' : "SSL_CERT_FILE={$previous}");
        }
    }

    public function testASelfSignedCertificate(): void
    {
        $certificate = SelfSignedCertificate::create($this->directory, ['localhost', '*.app.internal', '10.1.2.3', '::1'], 7);

        if (PHP_OS_FAMILY !== 'Windows') { // no modes there: the temporary folder is the user's own
            self::assertSame(0o600, fileperms($certificate->getKeyFile()) & 0o777, 'the key is readable by its owner only');
        }
        $listed = scandir($this->directory);
        self::assertSame(['certificate.pem', 'key.pem'], array_values(array_diff($listed === false ? [] : $listed, ['.', '..'])), 'nothing else is left');
        $parsed = self::parsed($certificate);
        self::assertSame('DNS:localhost, DNS:*.app.internal, IP Address:10.1.2.3, IP Address:0:0:0:0:0:0:0:1', $parsed['subjectAltName']);
        self::assertStringContainsString('CA:FALSE', $parsed['basicConstraints']);
        self::assertEqualsWithDelta(7 * 86400, $parsed['validTo'] - $parsed['validFrom'], 1);

        $again = SelfSignedCertificate::create($this->directory);
        self::assertNotSame($parsed['serial'], self::parsed($again)['serial'], 'a second one replaces the first');

        foreach (["localhost,DNS:evil.example", "a\nb", 'bad name', '', '-leading.example'] as $name) {
            try {
                SelfSignedCertificate::create($this->directory, [$name]);
                self::fail('accepted the name ' . json_encode($name));
            } catch (InvalidArgumentException $refused) {
                self::assertStringContainsString('is neither a host name nor an IP address', $refused->getMessage());
            }
        }
        foreach ([0, 826] as $days) {
            try {
                SelfSignedCertificate::create($this->directory, days: $days);
                self::fail("accepted {$days} days");
            } catch (InvalidArgumentException) {
            }
        }
        try {
            SelfSignedCertificate::create($this->directory . '/missing');
            self::fail('wrote into a missing directory');
        } catch (NetworkException $refused) {
            self::assertSame('cannot write a certificate into "' . $this->directory . '/missing": not a writable directory', $refused->getMessage());
        }
    }

    /** Starts an HTTPS server answering `POST /hello` and `GET /hello`; returns its port. */
    private function serve(Certificate $certificate): int
    {
        $this->server = new HttpServer(new NullLogger());
        $this->server->route('POST', '/hello', static fn(Request $request): Response => new Response(200, [], 'hello ' . $request->getBody()->buffer()));
        $this->server->route('GET', '/hello', static fn(): Response => new Response(200, [], 'hello'));
        $this->server->expose('127.0.0.1:0', Tls::server($certificate->getCertFile(), $certificate->getKeyFile()));
        $this->server->start();

        return self::port($this->server);
    }

    private static function port(HttpServer $server): int
    {
        $address = $server->addresses()[0] ?? self::fail('the server listens nowhere');

        return (int) substr($address, (int) strrpos($address, ':') + 1);
    }

    /** Removes a directory of this test, dot files and one level of subdirectories included. */
    private static function remove(string $directory): void
    {
        $entries = scandir($directory);
        foreach (array_diff($entries === false ? [] : $entries, ['.', '..']) as $entry) {
            $path = $directory . '/' . $entry;
            is_dir($path) ? self::remove($path) : unlink($path);
        }
        rmdir($directory);
    }

    /** @return array{subjectAltName: string, basicConstraints: string, validFrom: int, validTo: int, serial: string} */
    private static function parsed(Certificate $certificate): array
    {
        $parsed = openssl_x509_parse((string) file_get_contents($certificate->getCertFile()));
        self::assertIsArray($parsed);
        $extensions = $parsed['extensions'] ?? null;
        self::assertIsArray($extensions);
        [$alternatives, $constraints, $from, $to, $serial] = [$extensions['subjectAltName'] ?? null, $extensions['basicConstraints'] ?? null, $parsed['validFrom_time_t'] ?? null, $parsed['validTo_time_t'] ?? null, $parsed['serialNumber'] ?? null];
        self::assertIsString($alternatives);
        self::assertIsString($constraints);
        self::assertIsInt($from);
        self::assertIsInt($to);
        self::assertIsString($serial);

        return ['subjectAltName' => $alternatives, 'basicConstraints' => $constraints, 'validFrom' => $from, 'validTo' => $to, 'serial' => $serial];
    }

    private static function chain(\Throwable $error): string
    {
        $messages = [];
        for ($current = $error; $current !== null; $current = $current->getPrevious()) {
            $messages[] = $current->getMessage();
        }

        return implode(' <- ', $messages);
    }
}
