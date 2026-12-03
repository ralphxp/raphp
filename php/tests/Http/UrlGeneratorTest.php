<?php

declare(strict_types=1);

namespace Raphp\Tests\Http;

use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request as ClientRequest;
use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use DateTimeImmutable;
use InvalidArgumentException;
use League\Uri\Http;
use LogicException;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Raphp\Crypto\Crypto;
use Raphp\Http\HttpServer;
use Raphp\Http\Router;
use Raphp\Http\UrlGenerator;
use Raphp\Http\UrlSigner;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\MovableClock;

/**
 * Named routes and URLs (plan P9.5): every route of a test app round-trips through a real server with awkward
 * values; an encoded slash stays inside its segment; absolute URLs from a base; signed URLs refused when changed,
 * moved, made with another key or expired.
 */
final class UrlGeneratorTest extends AsyncTestCase
{
    private const array AWKWARD = ['42', 'a b', 'a/b', '..', '.', 'x?y#z', '100%+&=;', 'é😀', '%2F', ' ', '~-._'];

    private ?HttpServer $server = null;

    private HttpClient $client;

    private MovableClock $clock;

    private UrlSigner $signer;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = HttpClientBuilder::buildDefault();
        $this->clock = new MovableClock(new DateTimeImmutable('2026-12-02 12:00:00'));
        $this->key = Crypto::newKey();
        $this->signer = new UrlSigner([$this->key], $this->clock);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        parent::tearDown();
    }

    public function testEveryRouteRoundTripsWithAnyParameterAndQueryValue(): void
    {
        $urls = $this->start();
        $routes = [
            'home' => [],
            'user' => ['id' => null],
            'file' => ['dir' => null, 'name' => null],
            'spaced' => ['x' => null],
            'post' => ['year' => '2026', 'slug' => null],
        ];
        foreach ($routes as $name => $parameters) {
            foreach (self::AWKWARD as $value) {
                $filled = array_map(static fn(?string $v): string => $v ?? $value, $parameters);
                $url = $urls->absolute($name, $filled, ['q' => $value, 'list' => [$value, 'b']]);
                $echo = json_decode($this->get($url), true, 8, JSON_THROW_ON_ERROR);
                self::assertSame(['route' => $name, 'parameters' => $filled, 'q' => $value, 'list' => [$value, 'b']], $echo, "{$name} with " . json_encode($value) . ": {$url}");
            }
        }
    }

    public function testPathsAndAbsoluteUrls(): void
    {
        $router = $this->router();
        $urls = new UrlGenerator($router);

        self::assertSame('/', $urls->path('home'));
        self::assertSame('/users/42?tab=posts&page=2', $urls->path('user', ['id' => 42], ['tab' => 'posts', 'page' => 2, 'none' => null]));
        self::assertSame('/files/a%2Fb/c%20d', $urls->path('file', ['dir' => 'a/b', 'name' => 'c d']));
        self::assertSame('/files/%2E%2E/%2E', $urls->path('file', ['dir' => '..', 'name' => '.']));
        self::assertSame('/a%20b/x', $urls->path('spaced', ['x' => 'x']));
        self::assertSame('/posts/2026/hello/', $urls->path('post', ['year' => 2026, 'slug' => 'hello']));
        self::assertSame('/users/1?tag=a&tag=b&on=1&off=0&n=1.5', $urls->path('user', ['id' => 1], ['tag' => ['a', 'b'], 'on' => true, 'off' => false, 'n' => 1.5]));

        self::assertSame('https://example.org/users/42', (new UrlGenerator($router, 'https://example.org'))->absolute('user', ['id' => 42]));
        self::assertSame('https://example.org/app/users/42', (new UrlGenerator($router, 'https://example.org/app/'))->absolute('user', ['id' => 42]), 'a base with a prefix, trailing slash dropped');
        self::assertSame('http://localhost:8080/', (new UrlGenerator($router, 'http://localhost:8080'))->absolute('home'));
    }

    public function testWhatCannotMakeAUrlIsRefusedWithAReason(): void
    {
        $router = $this->router();
        $urls = new UrlGenerator($router);
        foreach ([
            [static fn() => $urls->path('nope'), 'there is no route named "nope"'],
            [static fn() => $urls->path('user'), 'the route "user" (/users/{id}) needs the parameter "id"'],
            [static fn() => $urls->path('user', ['id' => '']), 'the parameter "id" of the route "user" cannot be empty'],
            [static fn() => $urls->path('user', ['id' => 1, 'tab' => 'x']), 'the route "user" (/users/{id}) has no parameter "tab": put it in the query'],
            [static fn() => $urls->path('home', [], ['a' => ['k' => 'v']]), 'the query value "a" is text, a number, true or false, or a list of them'],
            [static fn() => $urls->path('home', [], ['a' => [['x']]]), 'the query value "a" is text, a number, true or false, or a list of them'],
            [static fn() => new UrlGenerator($router, 'ftp://example.org'), 'a base URL is http:// or https://'],
            [static fn() => new UrlGenerator($router, 'https://example.org/?a=b'), 'a base URL is http:// or https://'],
            [static fn() => new UrlGenerator($router, 'https://example.org/#top'), 'a base URL is http:// or https://'],
            [static fn() => new UrlGenerator($router, '/relative'), 'a base URL is http:// or https://'],
            [static fn() => $router->add('GET', '/other', self::handler(), 'user'), 'there is already a route named "user"'],
            [static fn() => $router->add('GET', '/other', self::handler(), 'has space'), 'a route name is letters, digits and _ . : -, not "has space"'],
            [static fn() => $router->add('GET', '/users/{other}', self::handler()), 'there is already a route GET /users/{other}'],
            [fn() => $this->signer->sign('/x?expires=1', 60), 'a signed URL adds expires and signature itself'],
            [fn() => $this->signer->sign('/x?a=1&signature=1', 60), 'a signed URL adds expires and signature itself'],
            [fn() => $this->signer->sign('/x', 0), 'a signed URL lasts 1 second or more, not 0'],
            [static fn() => new UrlSigner([]), 'a URL signer needs a key'],
            [static fn() => new UrlSigner(['short']), 'a URL signing key is 32 bytes long'],
        ] as [$make, $message]) {
            try {
                $make();
                self::fail("accepted: {$message}");
            } catch (InvalidArgumentException $error) {
                self::assertStringStartsWith($message, $error->getMessage());
            }
        }
        foreach ([
            [static fn() => $urls->absolute('home'), 'absolute URLs need a base'],
            [static fn() => $urls->signed('home'), 'signed URLs need a signer'],
        ] as [$make, $message]) {
            try {
                $make();
                self::fail("accepted: {$message}");
            } catch (LogicException $error) {
                self::assertStringStartsWith($message, $error->getMessage());
            }
        }
    }

    public function testAnEncodedSlashStaysInItsSegment(): void
    {
        $router = $this->router();

        self::assertSame(['route' => 'user', 'parameters' => ['id' => 'a/b'], 'q' => null, 'list' => []], $this->route($router, '/users/a%2Fb'));
        self::assertSame(['route' => 'file', 'parameters' => ['dir' => 'a', 'name' => 'b'], 'q' => null, 'list' => []], $this->route($router, '/files/a/b'));
        self::assertSame(404, $router->handleRequest($this->request('/files/a%2Fb'))->getStatus(), 'one segment, not two');
        self::assertSame(404, $router->handleRequest($this->request('/users/'))->getStatus(), 'a parameter is never empty');
        self::assertSame(404, $router->handleRequest($this->request('/posts/2026/x'))->getStatus(), 'the trailing slash counts');
        self::assertSame(['route' => 'spaced', 'parameters' => ['x' => 'y'], 'q' => null, 'list' => []], $this->route($router, '/a%20b/y'));
    }

    public function testASignedUrlWorksUntilItExpiresAndOnlyAsGiven(): void
    {
        $urls = $this->start(base: true);
        $link = $urls->signed('invoice', ['id' => 'a/7'], ['size' => 'small'], seconds: 600);
        self::assertMatchesRegularExpression('#\Ahttp://127\.0\.0\.1:\d+/invoices/a%2F7\?size=small&expires=\d+&signature=[A-Za-z0-9_-]{43}\z#', $link);

        self::assertSame('invoice a/7 small', $this->get($link));
        $this->clock->advance(599);
        self::assertSame('invoice a/7 small', $this->get($link), 'until the last second');

        $path = (string) parse_url($link, PHP_URL_PATH) . '?' . (string) parse_url($link, PHP_URL_QUERY);
        $base = substr($link, 0, strlen($link) - strlen($path));
        [$query, $signature] = explode('&signature=', (string) parse_url($link, PHP_URL_QUERY));
        $other = (new UrlSigner([Crypto::newKey()], $this->clock))->sign('/invoices/a%2F7?size=small', 600);
        foreach ([
            str_replace('/invoices/a%2F7', '/invoices/a%2F8', $link) => 'This link has been changed, or was not made here.',
            str_replace('size=small', 'size=large', $link) => 'This link has been changed, or was not made here.',
            (string) preg_replace('/expires=\d+/', 'expires=9999999999', $link) => 'This link has been changed, or was not made here.',
            "{$link}&x=1" => 'This link has been changed, or was not made here.',
            "{$base}/invoices/a%2F7?{$query}" => 'This link is not signed.',
            "{$base}/invoices/a%2F7" => 'This link is not signed.',
            "{$base}/invoices/a%2F7?signature={$signature}" => 'This link has been changed, or was not made here.',
            "{$base}/invoices/a%2F7?{$query}&signature=***" => 'This link has been changed, or was not made here.',
            $base . $other => 'This link has been changed, or was not made here.',
        ] as $changed => $why) {
            self::assertSame($why . "\n", $this->get($changed), $changed);
        }

        $this->clock->advance(1);
        self::assertSame("This link has expired.\n", $this->get($link));
    }

    public function testAnOldKeyStillChecksAfterRotation(): void
    {
        $router = $this->router();
        $link = (new UrlGenerator($router, signer: $this->signer))->signed('invoice', ['id' => 1]);
        $rotated = new UrlSigner([Crypto::newKey(), $this->key], $this->clock);

        self::assertNull($rotated->check($this->request($link)));
        $fresh = (new UrlGenerator($router, signer: $rotated))->signed('invoice', ['id' => 1]);
        self::assertSame('this link has been changed, or was not made here', $this->signer->check($this->request($fresh)), 'the first key signs');
        self::assertSame('this link has been changed, or was not made here', (new UrlSigner([Crypto::newKey()], $this->clock))->check($this->request($link)));
    }

    private function start(bool $base = true): UrlGenerator
    {
        $server = new HttpServer(new Logger('test', [new NullHandler()]));
        $echo = static function (string $name): \Closure {
            return static fn(Request $request): Response => new Response(body: json_encode([
                'route' => $name,
                'parameters' => Router::parameters($request),
                'q' => $request->getQueryParameter('q'),
                'list' => $request->getQueryParameterArray('list'),
            ], JSON_THROW_ON_ERROR));
        };
        $server->route('GET', '/', $echo('home'), name: 'home');
        $server->route('GET', '/users/{id}', $echo('user'), name: 'user');
        $server->route('GET', '/files/{dir}/{name}', $echo('file'), name: 'file');
        $server->route('GET', '/a%20b/{x}', $echo('spaced'), name: 'spaced');
        $server->route('GET', '/posts/{year}/{slug}/', $echo('post'), name: 'post');
        $server->route('GET', '/invoices/{id}', $this->signer->protect(static fn(Request $request): Response => new Response(body: 'invoice ' . Router::parameters($request)['id'] . ' ' . $request->getQueryParameter('size'))), name: 'invoice');
        $server->expose('127.0.0.1:0');
        $server->start();
        $this->server = $server;

        return $server->urls(base: $base ? 'http://' . $server->addresses()[0] : null, signer: $this->signer);
    }

    private function router(): Router
    {
        $router = new Router();
        foreach ([['/', 'home'], ['/users/{id}', 'user'], ['/files/{dir}/{name}', 'file'], ['/a%20b/{x}', 'spaced'], ['/posts/{year}/{slug}/', 'post'], ['/invoices/{id}', 'invoice']] as [$pattern, $name]) {
            $router->add('GET', $pattern, new ClosureRequestHandler(static fn(Request $request): Response => new Response(body: json_encode([
                'route' => $name,
                'parameters' => Router::parameters($request),
                'q' => $request->getQueryParameter('q'),
                'list' => $request->getQueryParameterArray('list'),
            ], JSON_THROW_ON_ERROR))), $name);
        }

        return $router;
    }

    /** @return array<array-key, mixed> */
    private function route(Router $router, string $path): array
    {
        $decoded = json_decode(\Amp\ByteStream\buffer($router->handleRequest($this->request($path))->getBody()), true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private static function handler(): ClosureRequestHandler
    {
        return new ClosureRequestHandler(static fn(): Response => new Response());
    }

    private function request(string $url): Request
    {
        return new Request(self::createStub(Client::class), 'GET', Http::new(str_starts_with($url, 'http') ? $url : "http://example.org{$url}"));
    }

    private function get(string $url): string
    {
        return $this->client->request(new ClientRequest($url))->getBody()->buffer();
    }
}
