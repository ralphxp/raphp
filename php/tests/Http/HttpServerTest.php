<?php

declare(strict_types=1);

namespace Raphp\Tests\Http;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\Group;

use function Raphp\Async\async;

use Raphp\Async\DeferredFuture;

use function Raphp\Async\delay;

use Raphp\Async\TimeoutCancellation;
use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\LogLevel;
use Raphp\Core\Logging\MemoryHandler;
use Raphp\Http\Client\Request as ClientRequest;
use Raphp\Http\Client\Response as ClientResponse;
use Raphp\Http\HttpClient;
use Raphp\Http\HttpServer;
use Raphp\Http\Router;
use Raphp\Http\Server\HttpErrorException;
use Raphp\Http\Server\Middleware;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;
use Raphp\Http\ServerLimits;
use Raphp\Network\SocketNetwork;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\ChildProcess;
use Raphp\Tests\Support\Platform;
use RuntimeException;

/**
 * The HTTP server (plan P7.2) on localhost, with Amp's client: routes, middleware, errors, limits, concurrency, and
 * stopping with requests in flight, also under the real kernel on Ctrl-C.
 */
final class HttpServerTest extends AsyncTestCase
{
    private MemoryHandler $logs;

    private ?HttpServer $server = null;

    private HttpClient $client;

    private string $base = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->logs = new MemoryHandler();
        $this->client = (new HttpClient());
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        self::assertSame([], $this->loopErrors);
        parent::tearDown();
    }

    public function testRoutesWithParametersHeadNotFoundAndMethodNotAllowed(): void
    {
        $this->start(function (HttpServer $server): void {
            $server->route('GET', '/files/{id}/parts/{part}', static fn(Request $r): Response => new Response(body: json_encode(Router::parameters($r), JSON_THROW_ON_ERROR)));
            $server->route('POST', '/files/{id}/parts/{part}', static fn(): Response => new Response(body: 'posted'));
            $server->route('DELETE', '/files/{id}/parts/{part}', static fn(): Response => new Response(body: 'deleted'));
            $server->route('GET', '/', static fn(): Response => new Response(body: 'root'));
        });

        self::assertSame('{"id":"42","part":"a b"}', $this->get('/files/42/parts/a%20b')->getBody()->buffer(), 'parameters are decoded');
        self::assertSame('root', $this->get('/')->getBody()->buffer());
        $head = $this->client->request(new ClientRequest("{$this->base}/files/1/parts/2", 'HEAD'));
        self::assertSame(200, $head->getStatus(), 'HEAD is answered by the GET route');
        self::assertSame(404, $this->get('/nothing/here')->getStatus());
        $put = $this->client->request(new ClientRequest("{$this->base}/files/1/parts/2", 'PUT'));
        self::assertSame(405, $put->getStatus());
        self::assertSame('DELETE, GET, POST', $put->getHeader('allow'));
    }

    public function testMiddlewareRunsInTheOrderAddedAroundEveryRoute(): void
    {
        $this->start(function (HttpServer $server): void {
            $server->addMiddleware(self::tag('outer'));
            $server->addMiddleware(self::tag('inner'));
            $server->route('GET', '/', static fn(Request $r): Response => new Response(body: (string) $r->getHeader('x-trail')));
        });

        $response = $this->get('/');

        self::assertSame('outer,inner', $response->getBody()->buffer(), 'the request passes outer, then inner');
        self::assertSame(['inner', 'outer'], $response->getHeaderArray('x-back'), 'the response passes inner, then outer');
    }

    public function testAThrowingHandlerIsAnswered500AndLoggedAndTheServerCarriesOn(): void
    {
        $this->start(function (HttpServer $server): void {
            $server->route('GET', '/broken', static fn(): never => throw new RuntimeException('the handler broke'));
            $server->route('GET', '/teapot', static fn(): never => throw new HttpErrorException(418, 'Short and stout', null, ['X-Pot' => 'tea']));
            $server->route('GET', '/fine', static fn(): Response => new Response(body: 'fine'));
        });

        self::assertSame(500, $this->get('/broken')->getStatus());
        $teapot = $this->get('/teapot');
        self::assertSame(418, $teapot->getStatus(), 'an HTTP error keeps its status');
        self::assertSame("Short and stout\n", $teapot->getBody()->buffer());
        self::assertSame('tea', $teapot->getHeader('x-pot'), 'and its headers');
        self::assertSame('fine', $this->get('/fine')->getBody()->buffer());

        $errors = array_values(array_filter($this->logs->getRecords(), static fn($record): bool => $record->level === LogLevel::Error));
        self::assertCount(1, $errors);
        self::assertSame('an HTTP handler failed', $errors[0]->message);
        self::assertSame(['GET', '/broken'], [$errors[0]->context['method'] ?? null, $errors[0]->context['path'] ?? null]);
    }

    public function testABodyOverTheLimitIsAnswered413(): void
    {
        $read = 0;
        $this->start(function (HttpServer $server) use (&$read): void {
            $server->route('POST', '/upload', static function (Request $r) use (&$read): Response {
                $read = strlen($r->getBody()->buffer());

                return new Response(body: 'stored');
            });
        }, new ServerLimits(bodyBytes: 64 * 1024));

        $small = $this->client->request(new ClientRequest("{$this->base}/upload", 'POST', str_repeat('a', 1000)));
        self::assertSame('stored', $small->getBody()->buffer());
        self::assertSame(1000, $read);

        // A client announces 4 MiB and sends one byte past the limit: the server answers then, having read 64 KiB of
        // the 4 MiB. (It also closes the connection, so a client still sending would see a broken pipe.)
        $socket = (new SocketNetwork())->connect('tcp://' . ($this->server?->addresses()[0] ?? ''));
        $socket->write("POST /upload HTTP/1.1\r\nHost: test\r\nContent-Length: " . (4 * 1024 * 1024) . "\r\n\r\n" . str_repeat('b', 64 * 1024 + 1));
        $answer = (string) $socket->read(new TimeoutCancellation(5.0));
        $socket->close();
        self::assertMatchesRegularExpression('#\AHTTP/1\.[01] 413 #', $answer); // Amp writes its error answers in HTTP/1.0
        self::assertSame(1000, $read, 'the handler never had the big body');
    }

    public function testASlowHandlerDoesNotHoldUpOthers(): void
    {
        $this->start(function (HttpServer $server): void {
            $server->route('GET', '/slow', static function (): Response {
                delay(0.4);

                return new Response(body: 'slow');
            });
            $server->route('GET', '/fast', static fn(): Response => new Response(body: 'fast'));
        });
        $order = [];

        $slow = async(function () use (&$order): void {
            $this->get('/slow')->getBody()->buffer();
            $order[] = 'slow';
        });
        delay(0.05);
        $this->get('/fast')->getBody()->buffer();
        $order[] = 'fast';
        $slow->await();

        self::assertSame(['fast', 'slow'], $order);
    }

    public function testStoppingLetsARequestInFlightFinishAndRefusesNewOnes(): void
    {
        $entered = new DeferredFuture();
        $this->start(function (HttpServer $server) use ($entered): void {
            $server->route('GET', '/slow', static function () use ($entered): Response {
                $entered->complete();
                delay(0.3);

                return new Response(body: 'finished');
            });
        });
        $inFlight = async(fn(): ClientResponse => $this->get('/slow'));
        $entered->getFuture()->await(); // its handler is running: the request is in flight

        $this->server?->stop();
        $response = $inFlight->await();
        self::assertInstanceOf(ClientResponse::class, $response);

        self::assertSame(200, $response->getStatus());
        self::assertSame('finished', $response->getBody()->buffer());
        try {
            (new HttpClient())->request(new ClientRequest("{$this->base}/slow"));
            self::fail('expected the stopped server to refuse');
        } catch (\Raphp\Http\HttpClientException) {
        }
    }

    public function testItsMisuseIsRefused(): void
    {
        $server = new HttpServer(new Logger('t', [$this->logs]));
        foreach ([['get', '/'], ['GET', 'no-slash'], ['GET', '/a/{x}/{x}'], ['GET', '/a b'], ['GET', '/{1x}']] as [$method, $pattern]) {
            try {
                $server->route($method, $pattern, static fn(): Response => new Response());
                self::fail("expected a refusal of {$method} {$pattern}");
            } catch (InvalidArgumentException) {
            }
        }
        $server->route('GET', '/a/{x}', static fn(): Response => new Response());
        try {
            $server->route('GET', '/a/{y}', static fn(): Response => new Response());
            self::fail('the same route twice');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('already a route', $error->getMessage());
        }
        try {
            $server->start();
            self::fail('nothing exposed');
        } catch (LogicException $error) {
            self::assertStringContainsString('expose an address', $error->getMessage());
        }
        try {
            new ServerLimits(connections: 0);
            self::fail('a limit of 0');
        } catch (InvalidArgumentException $error) {
            self::assertSame('ServerLimits: connections must be at least 1', $error->getMessage());
        }
        $server->stop(); // before start: nothing to do
        self::assertSame([], $server->addresses());
    }

    public function testAStartedServerRefusesChangesAndASecondStart(): void
    {
        $this->start(static function (): void {});
        $server = $this->server;
        self::assertNotNull($server);
        foreach (['expose' => static fn() => $server->expose('127.0.0.1:0'), 'middleware' => static fn() => $server->addMiddleware(self::tag('late')), 'start' => $server->start(...)] as $what => $call) {
            try {
                $call();
                self::fail("{$what} after start");
            } catch (LogicException $error) {
                self::assertSame('the HTTP server has started already', $error->getMessage());
            }
        }
        self::assertCount(1, $server->addresses());
    }

    /** Ctrl-C with a request in flight, under the real kernel: the request is answered, then the process ends with 130. */
    #[Group('slow')]
    public function testCtrlCAnswersTheRequestInFlightThenExits130(): void
    {
        Platform::requireSignals();
        $result = (new ChildProcess())->run(__DIR__ . '/../Fixtures/http-server.php', [], [SIGINT], 15.0, "HANDLING\n");

        self::assertSame(130, $result->exitCode, $result->stderr);
        self::assertStringContainsString("ANSWERED 200 slow done\n", $result->stdout, 'answered before the process ended');
        self::assertStringContainsString("LISTENER CLOSED\n", $result->stdout, 'the kernel stopped the server');
    }

    /**
     * @param \Closure(HttpServer): void $routes
     */
    private function start(\Closure $routes, ServerLimits $limits = new ServerLimits()): void
    {
        $server = new HttpServer(new Logger('test', [$this->logs]), $limits);
        $routes($server);
        $server->expose('127.0.0.1:0');
        $server->start();
        $this->server = $server;
        $this->base = 'http://' . $server->addresses()[0];
    }

    private function get(string $path): ClientResponse
    {
        return $this->client->request(new ClientRequest($this->base . $path));
    }

    private static function tag(string $name): Middleware
    {
        return new readonly class ($name) implements Middleware {
            public function __construct(private string $name) {}

            public function handleRequest(Request $request, RequestHandler $requestHandler): Response
            {
                $trail = $request->getHeader('x-trail');
                $request->setHeader('x-trail', $trail === null ? $this->name : "{$trail},{$this->name}");
                $response = $requestHandler->handleRequest($request);
                $response->addHeader('x-back', $this->name);

                return $response;
            }
        };
    }
}
