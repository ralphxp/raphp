<?php

declare(strict_types=1);

namespace Raphp\Tests\Http;

use function Raphp\Async\delay;

use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\NullHandler;
use Raphp\Http\Client\Request as ClientRequest;
use Raphp\Http\HttpClient;
use Raphp\Http\HttpServer;
use Raphp\Http\Server\Response;
use Raphp\Network\SelfSignedCertificate;
use Raphp\Network\Tls;
use Raphp\Stream\ReadableIterableStream;
use Raphp\Tests\Support\AsyncTestCase;

/**
 * A response body that waits between its pieces reaches the client piece by piece, over HTTP/1.1 and HTTP/2 (F120: the
 * HTTP/1.1 server held the first piece until the second came, the HTTP/2 server until a frame was full).
 */
final class StreamedResponseTest extends AsyncTestCase
{
    private ?HttpServer $server = null;

    private string $directory = '';

    protected function tearDown(): void
    {
        $this->server?->stop();
        if ($this->directory !== '') {
            $files = glob($this->directory . '/*');
            foreach ($files === false ? [] : $files as $file) {
                unlink($file);
            }
            rmdir($this->directory);
        }
        self::assertSame([], $this->loopErrors);
        parent::tearDown();
    }

    public function testEachPieceArrivesWhenItIsMadeOverBothVersions(): void
    {
        $this->directory = sys_get_temp_dir() . '/raphp-streamed-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o700);
        $certificate = SelfSignedCertificate::create($this->directory);
        $this->server = new HttpServer(new Logger('test', [new NullHandler()]));
        $this->server->route('GET', '/ticks', static fn(): Response => new Response(body: new ReadableIterableStream((static function (): \Generator {
            yield 'first';
            delay(0.4);
            yield 'second';
        })())));
        $this->server->expose('127.0.0.1:0');
        $this->server->expose('127.0.0.1:0', Tls::server($certificate->getCertFile(), $certificate->getKeyFile()));
        $this->server->start();
        [$plain, $secure] = $this->server->addresses();
        $client = new HttpClient(tls: Tls::client($certificate->getCertFile()));

        foreach (["http://{$plain}/ticks" => '1.1', 'https://localhost:' . substr($secure, (int) strrpos($secure, ':') + 1) . '/ticks' => '2'] as $url => $version) {
            $client->request(new ClientRequest($url))->getBody()->buffer(); // the connection and its handshake first (F134)
            $started = hrtime(true);
            $response = $client->request(new ClientRequest($url));
            self::assertSame($version, $response->getProtocolVersion());
            $pieces = '';
            while (!str_contains($pieces, 'first')) {
                $pieces .= $response->getBody()->read() ?? self::fail("{$version}: the body ended early");
            }
            self::assertLessThan(0.3, (hrtime(true) - $started) / 1e9, "HTTP/{$version}: the first piece came only with the second");
            self::assertSame('firstsecond', $pieces . $response->getBody()->buffer(), "HTTP/{$version}");
        }
    }
}
