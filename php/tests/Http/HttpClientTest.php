<?php

declare(strict_types=1);

namespace Raphp\Tests\Http;

use InvalidArgumentException;

use function Raphp\Async\async;
use function Raphp\Async\await;

use Raphp\Async\CancelledException;
use Raphp\Async\DeferredCancellation;

use function Raphp\Async\delay;

use Raphp\Async\TimeoutCancellation;
use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\NullHandler;
use Raphp\Http\Client\ParseException;
use Raphp\Http\Client\Request as ClientRequest;
use Raphp\Http\Client\TimeoutException;
use Raphp\Http\ClientLimits;
use Raphp\Http\HttpClient;
use Raphp\Http\HttpClientException;
use Raphp\Http\HttpServer;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Network\SocketNetwork;
use Raphp\Socket\ServerSocket;
use Raphp\Stream\ReadableIterableStream;
use Raphp\Tests\Support\AsyncTestCase;

/**
 * The HTTP client (plan P7.3) against the P7.2 server on localhost: connection reuse, the response limit, cancelling,
 * redirects, errors, timeouts, and when a failed request is sent again.
 */
final class HttpClientTest extends AsyncTestCase
{
    private ?HttpServer $server = null;

    private ?ServerSocket $raw = null;

    private string $base = '';

    /** @var array<int, int> requests per server connection id */
    private array $connections = [];

    private int $sent = 0;

    /** For the broken server: read the request before closing the connection */
    private bool $readFirst = false;

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->raw?->close();
        self::assertSame([], $this->loopErrors);
        parent::tearDown();
    }

    public function testConcurrentRequestsReuseConnections(): void
    {
        $this->start();
        $client = new HttpClient(new ClientLimits(connectionsPerHost: 4));

        for ($i = 0; $i < 10; ++$i) {
            self::assertSame('hello', $client->request(new ClientRequest("{$this->base}/hello"))->getBody()->buffer());
        }
        self::assertCount(1, $this->connections, 'one after another: one connection');

        $this->connections = [];
        $bodies = await(array_map(fn(int $i) => async(fn(): string => $client->request(new ClientRequest("{$this->base}/hello?n={$i}"))->getBody()->buffer()), range(1, 200)));
        self::assertSame(array_fill(0, 200, 'hello'), array_values($bodies));
        self::assertSame(200, array_sum($this->connections));
        self::assertLessThanOrEqual(4, count($this->connections), '200 at once, at most 4 connections: ' . json_encode($this->connections));
    }

    public function testAResponseOverTheLimitIsRefusedWithoutBeingHeldWhole(): void
    {
        $this->start();
        $client = new HttpClient(new ClientLimits(responseBytes: 64 * 1024));

        $response = $client->request(new ClientRequest("{$this->base}/big"));
        self::assertSame(200, $response->getStatus(), 'the headers arrive; the body is refused while it is read');
        try {
            $response->getBody()->buffer();
            self::fail('a body over the limit was read');
        } catch (\Raphp\Stream\StreamException $error) {
            self::assertInstanceOf(ParseException::class, $error->getPrevious());
            self::assertStringContainsString('body size exceeded', $error->getMessage());
        }
        delay(0.3);
        self::assertLessThan(4 * 1024 * 1024, $this->sent, 'the server stopped well short of the 16 MiB it offered');

        self::assertSame('hello', $client->request(new ClientRequest("{$this->base}/hello"))->getBody()->buffer(), 'the client carries on');
        self::assertSame(1024 * 60, strlen($client->request(new ClientRequest("{$this->base}/sized/61440"))->getBody()->buffer()), 'under the limit is read whole');
    }

    public function testACancelledRequestFreesItsConnection(): void
    {
        $this->start();
        $client = new HttpClient(new ClientLimits(connectionsPerHost: 1));
        $cancel = new DeferredCancellation();
        $slow = async(fn() => $client->request(new ClientRequest("{$this->base}/slow"), $cancel->getCancellation()));
        delay(0.1);
        $cancel->cancel();
        try {
            $slow->await();
            self::fail('a cancelled request answered');
        } catch (CancelledException) {
        }

        // With one connection per host, a connection still held by the cancelled request would make this wait 5 s.
        $fast = $client->request(new ClientRequest("{$this->base}/hello"), new TimeoutCancellation(1.0));
        self::assertSame('hello', $fast->getBody()->buffer());
    }

    public function testRedirectsAreFollowedAsDocumented(): void
    {
        $this->start();
        $client = new HttpClient(new ClientLimits(redirects: 3));

        self::assertSame('POST 6 secret=-', $client->request(new ClientRequest("{$this->base}/echo", 'POST', 'a body'))->getBody()->buffer(), 'no redirect: the body is sent');
        $post = $client->request(new ClientRequest("{$this->base}/to/303/echo", 'POST', 'a body'));
        self::assertSame('GET 0 secret=-', $post->getBody()->buffer(), '303 after a POST: a GET without the body');
        self::assertSame(303, $post->getPreviousResponse()?->getStatus());

        self::assertSame('GET 0 secret=-', $client->request(new ClientRequest("{$this->base}/to/307/echo"))->getBody()->buffer(), '307 for a GET is followed');
        self::assertSame(307, $client->request(new ClientRequest("{$this->base}/to/307/echo", 'POST', 'x'))->getStatus(), '307 for a POST is handed back');

        $same = new ClientRequest("{$this->base}/to/302/echo");
        $same->setHeader('x-secret', 's3');
        self::assertSame('GET 0 secret=s3', $client->request($same)->getBody()->buffer(), 'the same host keeps the headers');
        $other = new ClientRequest("{$this->base}/to-localhost/echo");
        $other->setHeader('x-secret', 's3');
        self::assertSame('GET 0 secret=-', $client->request($other)->getBody()->buffer(), 'another host does not get them');

        self::assertSame('end', $client->request(new ClientRequest("{$this->base}/chain/3"))->getBody()->buffer(), '3 redirects, the limit');
        try {
            $client->request(new ClientRequest("{$this->base}/chain/4"));
            self::fail('4 redirects followed');
        } catch (HttpClientException $error) {
            self::assertStringStartsWith("GET \"{$this->base}/chain/4\": ", $error->getMessage());
        }

        $none = new HttpClient(new ClientLimits(redirects: 0));
        $back = $none->request(new ClientRequest("{$this->base}/to/302/echo"));
        self::assertSame(302, $back->getStatus(), 'redirects 0: handed back');
        self::assertSame('/echo', $back->getHeader('location'));
    }

    public function testErrorStatusesAreResponsesAndFailuresAreOneException(): void
    {
        $this->start();
        $client = new HttpClient(new ClientLimits(inactivityTimeout: 0.3));

        self::assertSame(404, $client->request(new ClientRequest("{$this->base}/nothing"))->getStatus());
        self::assertSame(500, $client->request(new ClientRequest("{$this->base}/broken"))->getStatus());

        // A timed-out GET is not sent again (Amp's own retry would send it three times).
        $this->connections = [];
        $started = microtime(true);
        try {
            $client->request(new ClientRequest("{$this->base}/slow"))->getBody()->buffer();
            self::fail('no timeout');
        } catch (HttpClientException $error) {
            self::assertInstanceOf(TimeoutException::class, $error->getPrevious());
            self::assertStringStartsWith("GET \"{$this->base}/slow\": ", $error->getMessage());
        }
        self::assertLessThan(1.5, microtime(true) - $started);
        self::assertSame(1, array_sum($this->connections), 'sent once');

        // Nobody listening: refused at once (one connect attempt, F78), the message naming the request.
        $port = $this->freePort();
        $started = microtime(true);
        try {
            $client->request(new ClientRequest("http://127.0.0.1:{$port}/x", 'DELETE'));
            self::fail('a connection to nothing');
        } catch (HttpClientException $error) {
            self::assertStringStartsWith("DELETE \"http://127.0.0.1:{$port}/x\": ", $error->getMessage());
        }
        self::assertLessThan(PHP_OS_FAMILY === 'Windows' ? 3.0 : 1.0, microtime(true) - $started); // Windows retries a refused connection for about 2 s
    }

    public function testOnlyARequestThatNeverReachedTheServerIsSentAgain(): void
    {
        $accepted = 0;
        $this->raw = (new SocketNetwork())->listen('tcp://127.0.0.1:0');
        $raw = $this->raw;
        async(function () use ($raw, &$accepted): void {
            while ($socket = $raw->accept()) {
                ++$accepted;
                if ($this->readFirst) {
                    $socket->read(); // the request arrives, then the connection breaks with no answer
                }
                $socket->close();
            }
        });
        $url = 'http://' . $raw->getAddress()->toString() . '/';
        $client = new HttpClient();

        // One connection per attempt, so no reconnecting without end (F79): a new connection that ends without an
        // answer is not tried again, whether or not the request reached the server (Amp's pool made 6 here).
        foreach (['close-at-once' => [false, 1], 'close-after-request' => [true, 1]] as $mode => [$readFirst, $expected]) {
            $this->readFirst = $readFirst;
            $accepted = 0;
            try {
                $client->request(new ClientRequest($url));
                self::fail('a broken connection answered');
            } catch (HttpClientException) {
            }
            self::assertSame($expected, $accepted, $mode);
        }
    }

    public function testAKeptConnectionTheServerClosedMeanwhileIsReplacedForARepeatableRequest(): void
    {
        $this->raw = (new SocketNetwork())->listen('tcp://127.0.0.1:0');
        $raw = $this->raw;
        $requests = [];
        async(static function () use ($raw, &$requests): void {
            while ($socket = $raw->accept()) {
                async(static function () use ($socket, &$requests): void {
                    $head = '';
                    while (!str_contains($head, "\r\n\r\n") && ($chunk = $socket->read()) !== null) {
                        $head .= $chunk;
                    }
                    $requests[] = strtok($head, "\r");
                    $socket->write("HTTP/1.1 200 OK\r\ncontent-length: 2\r\n\r\nok");
                    delay(0.05);
                    $socket->close(); // kept alive by the client, closed by the server while idle
                });
            }
        });
        $url = 'http://' . $raw->getAddress()->toString() . '/';
        $client = new HttpClient();

        self::assertSame('ok', $client->request(new ClientRequest($url))->getBody()->buffer());
        delay(0.1);
        self::assertSame('ok', $client->request(new ClientRequest($url))->getBody()->buffer(), 'a GET is sent again on a new connection');
        self::assertSame(['GET / HTTP/1.1', 'GET / HTTP/1.1'], $requests);

        delay(0.1);
        try {
            $client->request(new ClientRequest($url, 'POST', 'x'));
            self::fail('a POST on a closed connection answered');
        } catch (HttpClientException $error) {
            self::assertStringContainsString('closed the connection', $error->getMessage(), 'a POST is not sent twice');
        }
    }

    public function testItsLimitsAreChecked(): void
    {
        $refused = [
            'responseBytes' => static fn() => new ClientLimits(responseBytes: 0),
            'connectionsPerHost' => static fn() => new ClientLimits(connectionsPerHost: 0),
            'connectTimeout' => static fn() => new ClientLimits(connectTimeout: 0.0),
            'transferTimeout' => static fn() => new ClientLimits(transferTimeout: -1.0),
            'inactivityTimeout' => static fn() => new ClientLimits(inactivityTimeout: INF),
            'redirects' => static fn() => new ClientLimits(redirects: -1),
            'redirects ' => static fn() => new ClientLimits(redirects: 21),
        ];
        foreach ($refused as $name => $make) {
            try {
                $make();
                self::fail("accepted a bad {$name}");
            } catch (InvalidArgumentException $error) {
                self::assertStringStartsWith('ClientLimits: ' . trim($name) . ' must be', $error->getMessage());
            }
        }
        new ClientLimits(redirects: 0);
        new ClientLimits(redirects: 20);
        self::addToAssertionCount(2);
    }

    private function start(): void
    {
        $server = new HttpServer(new Logger('test', [new NullHandler()]));
        $server->addMiddleware(new readonly class ($this) implements \Raphp\Http\Server\Middleware {
            public function __construct(private HttpClientTest $test) {}

            public function handleRequest(Request $request, \Raphp\Http\Server\RequestHandler $requestHandler): Response
            {
                $this->test->counted($request->getClient()->getId());

                return $requestHandler->handleRequest($request);
            }
        });
        $server->route('GET', '/hello', static fn(): Response => new Response(body: 'hello'));
        $server->route('GET', '/broken', static fn(): never => throw new \RuntimeException('broken'));
        $server->route('GET', '/slow', static function (): Response {
            delay(5.0);

            return new Response(body: 'slow');
        });
        $server->route('GET', '/sized/{bytes}', static fn(Request $r): Response => new Response(body: str_repeat('s', (int) \Raphp\Http\Router::parameters($r)['bytes'])));
        $server->route('GET', '/big', function (): Response {
            $this->sent = 0;
            $chunks = (function (): \Generator {
                for ($i = 0; $i < 256; ++$i) {
                    yield str_repeat('b', 64 * 1024);
                    $this->sent += 64 * 1024;
                }
            })();

            return new Response(headers: ['content-length' => (string) (16 * 1024 * 1024)], body: new ReadableIterableStream($chunks));
        });
        $echo = static fn(Request $r): Response => new Response(body: $r->getMethod() . ' ' . strlen($r->getBody()->buffer()) . ' secret=' . ($r->getHeader('x-secret') ?? '-'));
        $server->route('GET', '/echo', $echo);
        $server->route('POST', '/echo', $echo);
        $redirect = static fn(Request $r): Response => new Response((int) \Raphp\Http\Router::parameters($r)['status'], ['location' => '/echo']);
        $server->route('GET', '/to/{status}/echo', $redirect);
        $server->route('POST', '/to/{status}/echo', $redirect);
        $server->route('GET', '/to-localhost/echo', static fn(Request $r): Response => new Response(302, ['location' => 'http://localhost:' . $r->getUri()->getPort() . '/echo']));
        $server->route('GET', '/chain/{n}', static function (Request $r): Response {
            $n = (int) \Raphp\Http\Router::parameters($r)['n'];

            return $n === 0 ? new Response(body: 'end') : new Response(302, ['location' => '/chain/' . ($n - 1)]);
        });
        $server->expose('127.0.0.1:0');
        $server->start();
        $this->server = $server;
        $this->base = 'http://' . $server->addresses()[0];
    }

    /** @internal called by the counting middleware */
    public function counted(int $connection): void
    {
        $this->connections[$connection] = ($this->connections[$connection] ?? 0) + 1;
    }

    private function freePort(): int
    {
        $socket = (new SocketNetwork())->listen('tcp://127.0.0.1:0');
        $address = $socket->getAddress()->toString();
        $socket->close();

        return (int) substr($address, (int) strrpos($address, ':') + 1);
    }
}
