<?php

declare(strict_types=1);

namespace Raphp\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\LogLevel;
use Raphp\Core\Logging\MemoryHandler;
use Raphp\Http\Client\Request as ClientRequest;
use Raphp\Http\Client\Response as ClientResponse;
use Raphp\Http\ErrorPages;
use Raphp\Http\HttpClient;
use Raphp\Http\HttpServer;
use Raphp\Http\RequestTracing;
use Raphp\Http\Server\HttpErrorException;
use Raphp\Http\Server\Middleware;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;
use Raphp\Http\ServerLimits;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tracing\Tracer;
use RuntimeException;

/**
 * Error pages (plan P11.4): exceptions, `HttpErrorException`s and paths with no route answered as HTML or JSON, the
 * application's own pages, details only in debug, the request's id in the answer and in the log with the trace.
 */
final class ErrorPagesTest extends AsyncTestCase
{
    private ?HttpServer $server = null;

    private MemoryHandler $logs;

    private string $base = '';

    private string $pages = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->logs = new MemoryHandler();
        $this->pages = sys_get_temp_dir() . '/raphp-pages-' . bin2hex(random_bytes(4));
        mkdir($this->pages);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        exec('rm -rf ' . escapeshellarg($this->pages));
        self::assertSame([], $this->loopErrors);
        parent::tearDown();
    }

    public function testAnExceptionIsA500PageWithTheRequestIdAndTheTraceInTheLog(): void
    {
        $this->serve(tracing: true);

        $response = $this->get('/boom');
        $body = $response->getBody()->buffer();
        $id = $response->getHeader('x-request-id');
        self::assertIsString($id);
        self::assertSame(500, $response->getStatus());
        self::assertSame('text/html; charset=utf-8', $response->getHeader('content-type'));
        self::assertSame('no-store', $response->getHeader('cache-control'));
        self::assertStringContainsString('<h1>500 Internal Server Error</h1>', $body);
        self::assertStringContainsString("Request {$id}", $body, 'the id the log line has too');
        self::assertStringNotContainsString('the secret cause', $body, 'no details unless debug');
        self::assertStringNotContainsString('RuntimeException', $body);

        $failures = array_values(array_filter($this->logs->getRecords(), static fn($record): bool => $record->message === 'an HTTP handler failed'));
        self::assertCount(1, $failures);
        self::assertSame(LogLevel::Error, $failures[0]->level);
        self::assertSame($id, $failures[0]->context['request_id'] ?? null);
        self::assertInstanceOf(RuntimeException::class, $failures[0]->context['exception'] ?? null);
        self::assertIsString($failures[0]->context['trace'] ?? null);
        self::assertStringContainsString('#0 ', $failures[0]->context['trace'], 'the stack trace');
    }

    public function testAJsonClientGetsJson(): void
    {
        $this->serve();

        $response = $this->get('/boom', 'application/json');
        self::assertSame(500, $response->getStatus());
        self::assertSame('application/json', $response->getHeader('content-type'));
        $body = json_decode($response->getBody()->buffer(), true);
        self::assertIsArray($body);
        self::assertIsArray($body['error'] ?? null);
        self::assertSame(['status', 'message', 'request_id'], array_keys($body['error']));
        self::assertSame([500, 'Internal Server Error'], [$body['error']['status'], $body['error']['message']]);
        self::assertIsString($body['error']['request_id']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $body['error']['request_id'], 'an id even without tracing');
        self::assertSame($body['error']['request_id'], $this->logs->getRecords()[0]->context['request_id'] ?? null);

        $error = $this->getJson('/forbidden', 'text/html;q=0.5, application/problem+json');
        self::assertSame(['status' => 403, 'message' => 'Members <only>', 'request_id' => $error['request_id']], $error);
    }

    public function testDebugAddsTheDetailsEscaped(): void
    {
        $this->serve(debug: true);

        $body = $this->get('/boom')->getBody()->buffer();
        self::assertStringContainsString('<h2>RuntimeException</h2>', $body);
        self::assertStringContainsString('the secret cause &lt;b&gt;', $body, 'escaped');
        self::assertStringContainsString(basename(__FILE__) . ':', $body);
        self::assertStringContainsString('#0 ', $body);

        $error = $this->getJson('/boom', 'application/json');
        self::assertIsArray($error['details'] ?? null);
        self::assertSame(RuntimeException::class, $error['details']['class']);
        self::assertSame('the secret cause <b>', $error['details']['message']);
        self::assertSame(__FILE__, $error['details']['file']);
        self::assertIsInt($error['details']['line']);
        self::assertIsList($error['details']['trace']);
        self::assertArrayNotHasKey('details', $this->getJson('/forbidden', 'application/json'), 'an HttpErrorException is not a failure');
    }

    public function testAnHttpErrorKeepsItsStatusAndReasonAndIsNotLogged(): void
    {
        $this->serve();

        $response = $this->get('/forbidden');
        self::assertSame(403, $response->getStatus());
        $body = $response->getBody()->buffer();
        self::assertStringContainsString('<h1>403 Forbidden</h1>', $body);
        self::assertStringContainsString('<p>Members &lt;only&gt;</p>', $body);
        self::assertSame([], $this->logs->getRecords());

        $gone = $this->get('/gone');
        self::assertStringContainsString('<p>Gone</p>', $gone->getBody()->buffer(), 'no reason: the status\'s');
        self::assertSame('5', $gone->getHeader('retry-after'), 'the exception\'s headers on the page');
    }

    public function testTheApplicationsPagesAndTheRoutersOwnErrors(): void
    {
        file_put_contents("{$this->pages}/404.php", '<p>no <?= $e($message) ?> here (<?= $status ?>, <?= $e($title) ?>, <?= $details === null ? "plain" : "debug" ?>, <?= strlen($requestId) ?>)</p>');
        file_put_contents("{$this->pages}/500.php", '<?php throw new LogicException("the page itself is broken");');
        $this->serve();

        $missing = $this->get('/nowhere');
        self::assertSame(404, $missing->getStatus());
        self::assertSame('<p>no Not Found here (404, Not Found, plain, 32)</p>', $missing->getBody()->buffer());

        $wrong = $this->client()->request(new ClientRequest("{$this->base}/forbidden", 'POST'));
        self::assertSame(405, $wrong->getStatus());
        self::assertSame('GET', $wrong->getHeader('allow'), 'the 405 keeps its allow');
        self::assertStringContainsString('<h1>405 Method Not Allowed</h1>', $wrong->getBody()->buffer(), 'no 405.php: Raphp\'s page');
        self::assertSame(404, $this->get('/nowhere', 'application/json')->getStatus());

        $broken = $this->get('/boom');
        self::assertSame(500, $broken->getStatus());
        self::assertStringContainsString('<h1>500 Internal Server Error</h1>', $broken->getBody()->buffer(), 'a page that fails: Raphp\'s');
        $messages = array_map(static fn($record): string => $record->message, $this->logs->getRecords());
        self::assertContains('the error page failed; Raphp\'s page was sent instead', $messages);
        self::assertSame(0, ob_get_level() - $this->outputLevel, 'no output buffer left open');
    }

    public function testAMiddlewaresExceptionGetsAPageToo(): void
    {
        $this->serve(tracing: true, middleware: new readonly class implements Middleware {
            public function handleRequest(Request $request, RequestHandler $requestHandler): Response
            {
                if ($request->getUri()->getPath() === '/guarded') {
                    throw new RuntimeException('the middleware failed');
                }

                return $requestHandler->handleRequest($request);
            }
        });

        $response = $this->get('/guarded', 'application/json');
        self::assertSame(500, $response->getStatus());
        self::assertSame('application/json', $response->getHeader('content-type'));
        self::assertSame(200, $this->get('/ok')->getStatus());
        $missing = $this->get('/nowhere', 'application/json');
        $error = json_decode($missing->getBody()->buffer(), true);
        self::assertIsArray($error);
        self::assertIsArray($error['error'] ?? null);
        self::assertSame($missing->getHeader('x-request-id'), $error['error']['request_id'] ?? null, 'answered once, by the inner boundary, inside the trace');
        self::assertStringContainsString('<h1>404 Not Found</h1>', $this->get('/nowhere')->getBody()->buffer());
    }

    public function testTheClientsOwnMistakesAreStillTheServers(): void
    {
        $this->serve(limits: new ServerLimits(bodyBytes: 10, compression: false));

        $response = $this->client()->request(new ClientRequest("{$this->base}/ok", 'POST', str_repeat('x', 100)));
        self::assertSame(413, $response->getStatus(), 'a body over the limit, answered by the server as before');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function accepts(): iterable
    {
        yield 'nothing' => ['', false];
        yield 'any' => ['*/*', false];
        yield 'json' => ['application/json', true];
        yield 'a json type' => ['application/problem+json', true];
        yield 'a browser' => ['text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', false];
        yield 'json first, same quality' => ['application/json, text/html', true];
        yield 'html first, same quality' => ['text/html, application/json', false];
        yield 'json preferred by quality' => ['text/html;q=0.4, application/json', true];
        yield 'html preferred by quality' => ['application/json;q=0.5, text/html', false];
        yield 'json refused' => ['application/json;q=0', false];
        yield 'case and spaces' => [' Application/JSON ; Q=0.9 , TEXT/HTML ; q=0.8', true];
        yield 'an upper-case Q' => ['application/json;Q=0.7, text/html', false];
        yield 'xhtml over json' => ['application/xhtml+xml, application/json;q=0.9', false];
        yield 'a bad quality' => ['application/json;q=x', true];
        yield 'the better of two json' => ['application/ld+json;q=0.9, text/html;q=0.5, application/json;q=0.1', true];
        yield 'the better of two html' => ['text/html;q=0.9, application/json;q=0.5, application/xhtml+xml;q=0.1', false];
    }

    #[DataProvider('accepts')]
    public function testWhoWantsJson(string $accept, bool $json): void
    {
        self::assertSame($json, ErrorPages::wantsJson($accept));
    }

    private int $outputLevel = 0;

    public function testAnHttpErrorsHeadersAreByLowerCaseName(): void
    {
        self::assertSame(['retry-after' => '5', 'www-authenticate' => 'Bearer'], (new HttpErrorException(429, null, null, ['Retry-After' => '5', 'WWW-Authenticate' => 'Bearer']))->getHeaders());
        self::assertSame([], (new HttpErrorException(404))->getHeaders());
        try {
            new HttpErrorException(429, null, null, ['' => 'x']);
            self::fail('a header with no name');
        } catch (\InvalidArgumentException $error) {
            self::assertSame('a header has a name', $error->getMessage());
        }
    }

    private function serve(bool $debug = false, bool $tracing = false, ?Middleware $middleware = null, ServerLimits $limits = new ServerLimits(compression: false)): void
    {
        $this->outputLevel = ob_get_level();
        $logger = new Logger('test', [$this->logs]);
        $server = new HttpServer($logger, $limits);
        $server->useErrorPages(new ErrorPages($this->pages, $debug, $logger));
        if ($tracing) {
            $server->addMiddleware(new RequestTracing(new Tracer($logger, \Psr\Log\LogLevel::DEBUG)));
        }
        if ($middleware !== null) {
            $server->addMiddleware($middleware);
        }
        $server->route('GET', '/boom', static fn(): Response => throw new RuntimeException('the secret cause <b>'));
        $server->route('GET', '/forbidden', static fn(): Response => throw new HttpErrorException(403, 'Members <only>'));
        $server->route('GET', '/gone', static fn(): Response => throw new HttpErrorException(410, null, null, ['Retry-After' => '5']));
        $server->route('GET', '/ok', static fn(): Response => new Response(body: 'ok'));
        $server->route('POST', '/ok', static fn(Request $request): Response => new Response(body: $request->getBody()->buffer()));
        $server->route('GET', '/guarded', static fn(): Response => new Response(body: 'not reached'));
        $server->expose('127.0.0.1:0');
        $server->start();
        $this->server = $server;
        $this->base = 'http://' . $server->addresses()[0];
    }

    private function client(): HttpClient
    {
        return new HttpClient();
    }

    private function get(string $path, string $accept = ''): ClientResponse
    {
        $request = new ClientRequest($this->base . $path);
        if ($accept !== '') {
            $request->setHeader('accept', $accept);
        }

        return $this->client()->request($request);
    }

    /** @return array<array-key, mixed> the `error` object */
    private function getJson(string $path, string $accept): array
    {
        $body = json_decode($this->get($path, $accept)->getBody()->buffer(), true);
        self::assertIsArray($body);
        self::assertIsArray($body['error'] ?? null);

        return $body['error'];
    }
}
