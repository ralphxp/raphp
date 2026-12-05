<?php

declare(strict_types=1);

namespace Raphp\Tests\Http;

use function Raphp\Async\delay;

use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\NullHandler;
use Raphp\Http\Client\Request as ClientRequest;
use Raphp\Http\Client\Response as ClientResponse;
use Raphp\Http\HttpClient;
use Raphp\Http\HttpServer;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Http\ServerLimits;
use Raphp\Network\SelfSignedCertificate;
use Raphp\Network\Tls;
use Raphp\Stream\ReadableIterableStream;
use Raphp\Tests\Support\AsyncTestCase;

/**
 * Response compression (plan P10.11): gzip for text the client accepts it for, over HTTP/1.1 and HTTP/2; everything
 * else as it is.
 */
final class CompressResponsesTest extends AsyncTestCase
{
    private ?HttpServer $server = null;

    private string $directory = '';

    private string $plain = '';

    private string $secure = '';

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

    public function testTextIsCompressedWhenTheClientAcceptsGzip(): void
    {
        $this->start();
        $text = str_repeat('hello world ', 100);

        foreach ([$this->plain, $this->secure] as $base) {
            $response = $this->get("{$base}/body?type=text/html;+charset=utf-8", 'gzip, deflate, br');
            self::assertSame(['gzip', 'accept-encoding'], [$response->getHeader('content-encoding'), $response->getHeader('vary')], $base);
            $compressed = $response->getBody()->buffer();
            self::assertLessThan(200, strlen($compressed));
            self::assertSame($text, gzdecode($compressed), $base);
        }
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function cases(): iterable
    {
        yield 'no accept-encoding' => ['text/plain', '', false];
        yield 'gzip with q=0' => ['text/plain', 'gzip;q=0, deflate', false];
        yield 'identity only' => ['text/plain', 'identity', false];
        yield 'any' => ['text/plain', 'br;q=1, *;q=0.5', true];
        yield 'any refused' => ['text/plain', '*;q=0', false];
        yield 'gzip before a refused any' => ['text/plain', 'gzip, *;q=0', true];
        yield 'JSON' => ['application/json', 'gzip', true];
        yield 'a JSON suffix' => ['application/problem+json', 'gzip', true];
        yield 'an XML suffix' => ['image/svg+xml', 'gzip', true];
        yield 'JavaScript' => ['application/javascript', 'gzip', true];
        yield 'an image' => ['image/png', 'gzip', false];
        yield 'bytes' => ['application/octet-stream', 'gzip', false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function testWhatIsCompressed(string $type, string $accept, bool $compressed): void
    {
        $this->start();

        $response = $this->get("{$this->plain}/body?type=" . urlencode($type), $accept);
        self::assertSame($compressed ? 'gzip' : null, $response->getHeader('content-encoding'));
        $body = $response->getBody()->buffer();
        self::assertSame(str_repeat('hello world ', 100), $compressed ? gzdecode($body) : $body);
    }

    public function testWhatIsLeftAsItIs(): void
    {
        $this->start();

        foreach (['/small' => null, '/encoded' => 'br', '/no-transform' => null, '/empty' => null] as $path => $encoding) {
            $response = $this->get($this->plain . $path, 'gzip');
            self::assertSame($encoding, $response->getHeader('content-encoding'), $path);
            self::assertNull($response->getHeader('vary'), $path);
        }
        $head = (new HttpClient())->request(self::withAccept(new ClientRequest("{$this->plain}/body?type=text/plain", 'HEAD'), 'gzip'));
        self::assertNull($head->getHeader('content-encoding'));
        self::assertSame('origin, accept-encoding', implode(', ', $this->get("{$this->plain}/varied", 'gzip')->getHeaderArray('vary')));
        self::assertSame(['Accept-Encoding'], $this->get("{$this->plain}/varied-already", 'gzip')->getHeaderArray('vary'), 'not named twice');
    }

    public function testAStreamsGivenLengthIsDroppedForTheCompressedOne(): void
    {
        $this->start();

        foreach ([$this->plain, $this->secure] as $base) {
            $response = $this->get("{$base}/stream-length", 'gzip');
            self::assertSame(['gzip', null], [$response->getHeader('content-encoding'), $response->getHeader('content-length')], $base);
            self::assertSame(str_repeat('x', 1200), gzdecode($response->getBody()->buffer()), $base);
        }
    }

    public function testAStreamIsCompressedAsItComes(): void
    {
        $this->start();

        foreach ([$this->plain, $this->secure] as $base) {
            // the connection (and the TLS handshake) first: the time below is the flush's alone (F134)
            $client = new HttpClient(tls: Tls::client($this->directory . '/certificate.pem'));
            $client->request(new ClientRequest("{$base}/small"))->getBody()->buffer();
            $started = hrtime(true);
            $response = $client->request(self::withAccept(new ClientRequest("{$base}/stream"), 'gzip'));
            self::assertSame('gzip', $response->getHeader('content-encoding'));
            $inflate = inflate_init(ZLIB_ENCODING_GZIP);
            self::assertNotFalse($inflate);
            $seen = '';
            while (!str_contains($seen, 'first')) {
                $seen .= (string) inflate_add($inflate, $response->getBody()->read() ?? self::fail('ended early'));
            }
            self::assertLessThan(0.3, (hrtime(true) - $started) / 1e9, "{$base}: the first piece came at once, flushed");
            self::assertSame('first second', $seen . inflate_add($inflate, $response->getBody()->buffer(), ZLIB_FINISH));
        }
    }

    public function testItCanBeTurnedOff(): void
    {
        $this->start(new ServerLimits(compression: false));

        self::assertNull($this->get("{$this->plain}/body?type=text/plain", 'gzip')->getHeader('content-encoding'));
    }

    private function get(string $url, string $accept): ClientResponse
    {
        return (new HttpClient(tls: Tls::client($this->directory . '/certificate.pem')))->request(self::withAccept(new ClientRequest($url), $accept));
    }

    private static function withAccept(ClientRequest $request, string $accept): ClientRequest
    {
        if ($accept !== '') {
            $request->setHeader('accept-encoding', $accept);
        }

        return $request;
    }

    private function start(ServerLimits $limits = new ServerLimits()): void
    {
        $this->directory = sys_get_temp_dir() . '/raphp-gzip-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o700);
        $certificate = SelfSignedCertificate::create($this->directory);
        $server = new HttpServer(new Logger('test', [new NullHandler()]), $limits);
        $text = str_repeat('hello world ', 100);
        $server->route('GET', '/body', static fn(Request $r): Response => new Response(200, ['content-type' => $r->getQueryParameter('type') ?? 'text/plain'], $text));
        $server->route('HEAD', '/body', static fn(): Response => new Response(200, ['content-type' => 'text/plain'], $text));
        $server->route('GET', '/small', static fn(): Response => new Response(200, ['content-type' => 'text/plain'], str_repeat('s', 859)));
        $server->route('GET', '/encoded', static fn(): Response => new Response(200, ['content-type' => 'text/plain', 'content-encoding' => 'br'], $text));
        $server->route('GET', '/no-transform', static fn(): Response => new Response(200, ['content-type' => 'text/plain', 'cache-control' => 'public, no-transform'], $text));
        $server->route('GET', '/empty', static fn(): Response => new Response(204));
        $server->route('GET', '/varied', static fn(): Response => new Response(200, ['content-type' => 'text/plain', 'vary' => 'origin'], $text));
        $server->route('GET', '/varied-already', static fn(): Response => new Response(200, ['content-type' => 'text/plain', 'vary' => 'Accept-Encoding'], $text));
        $server->route('GET', '/stream-length', static fn(): Response => new Response(200, ['content-type' => 'text/plain', 'content-length' => '1200'], new ReadableIterableStream([str_repeat('x', 600), str_repeat('x', 600)])));
        $server->route('GET', '/stream', static fn(): Response => new Response(200, ['content-type' => 'text/plain'], new ReadableIterableStream((static function (): \Generator {
            yield 'first ';
            delay(0.4);
            yield 'second';
        })())));
        $server->expose('127.0.0.1:0');
        $server->expose('127.0.0.1:0', Tls::server($certificate->getCertFile(), $certificate->getKeyFile()));
        $server->start();
        $this->server = $server;
        [$plain, $secure] = $server->addresses();
        $this->plain = "http://{$plain}";
        $this->secure = 'https://localhost:' . substr($secure, (int) strrpos($secure, ':') + 1);
    }
}
