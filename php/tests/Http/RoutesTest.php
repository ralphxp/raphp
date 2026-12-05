<?php

declare(strict_types=1);

namespace Raphp\Tests\Http;

use InvalidArgumentException;
use Raphp\Core\Container\Container;
use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\MemoryHandler;
use Raphp\Http\Client\Request as ClientRequest;
use Raphp\Http\Client\Response as ClientResponse;
use Raphp\Http\HttpClient;
use Raphp\Http\HttpServer;
use Raphp\Http\Router;
use Raphp\Http\Routes;
use Raphp\Http\Server\Middleware;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;
use Raphp\Tests\Support\AsyncTestCase;

/**
 * The route registrar of `routes/web.php` (P11.1, D99): methods, groups with prefixes, middleware and names, and
 * controllers made by the container; served for real on localhost.
 */
final class RoutesTest extends AsyncTestCase
{
    private ?HttpServer $server = null;

    private HttpClient $client;

    private MemoryHandler $logs;

    private string $base = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = new HttpClient();
        $this->logs = new MemoryHandler();
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        self::assertSame([], $this->loopErrors);
        parent::tearDown();
    }

    public function testMethodsAndMatchAddRoutesWithNames(): void
    {
        $server = $this->serve(static function (Routes $routes): void {
            $routes->get('/', static fn(): Response => new Response(body: 'home'), name: 'home');
            $routes->post('/items', static fn(): Response => new Response(body: 'post'));
            $routes->put('items/{id}/', static fn(): Response => new Response(body: 'put'));
            $routes->patch('/items/{id}', static fn(): Response => new Response(body: 'patch'));
            $routes->delete('/items/{id}', static fn(): Response => new Response(body: 'delete'), name: 'items.delete');
            $routes->match(['get', 'POST'], '/both', static fn(Request $r): Response => new Response(body: $r->getMethod()), name: 'both');
        });

        self::assertSame('home', $this->send('GET', '/'));
        self::assertSame('post', $this->send('POST', '/items'));
        self::assertSame('put', $this->send('PUT', '/items/1'), 'the slashes of a path are made one leading, none trailing');
        self::assertSame('patch', $this->send('PATCH', '/items/1'));
        self::assertSame('delete', $this->send('DELETE', '/items/1'));
        self::assertSame('GET', $this->send('GET', '/both'));
        self::assertSame('POST', $this->send('POST', '/both'));
        $urls = $server->urls();
        self::assertSame('/', $urls->path('home'));
        self::assertSame('/items/7', $urls->path('items.delete', ['id' => '7']));
        self::assertSame('/both', $urls->path('both'));
    }

    public function testGroupsAddPrefixesMiddlewareAndNamesAndNest(): void
    {
        $server = $this->serve(static function (Routes $routes): void {
            $routes->middleware(self::tag('global'));
            $routes->get('/open', static fn(): Response => new Response(body: 'open'));
            $routes->group(prefix: '/admin/', middleware: [self::tag('admin')], name: 'admin.', routes: static function (Routes $admin): void {
                $admin->get('', static fn(Request $r): Response => new Response(body: 'dash'), name: 'dash');
                $admin->group(prefix: 'users', middleware: [self::tag('users'), self::tag('more')], name: 'users.', routes: static function (Routes $users): void {
                    $users->get('/{id}', static fn(Request $r): Response => new Response(body: Router::parameters($r)['id']), name: 'show');
                });
            });
            $routes->get('/after', static fn(): Response => new Response(body: 'after'));
        });

        $open = $this->request('GET', '/open');
        self::assertSame('open', $open->getBody()->buffer());
        self::assertSame(['global'], $open->getHeaderArray('x-back'), 'a route outside the group has only the server\'s middleware');
        $dash = $this->request('GET', '/admin');
        self::assertSame('dash', $dash->getBody()->buffer(), 'an empty path in a group is the group\'s prefix');
        self::assertSame(['admin', 'global'], $dash->getHeaderArray('x-back'));
        $user = $this->request('GET', '/admin/users/9');
        self::assertSame('9', $user->getBody()->buffer());
        self::assertSame(['more', 'users', 'admin', 'global'], $user->getHeaderArray('x-back'), 'the outer group\'s middleware runs outside the inner\'s, the server\'s outermost');
        $after = $this->request('GET', '/after');
        self::assertSame(['global'], $after->getHeaderArray('x-back'), 'a group leaves the registrar it was made from alone');
        self::assertSame('/admin', $server->urls()->path('admin.dash'));
        self::assertSame('/admin/users/9', $server->urls()->path('admin.users.show', ['id' => '9']));
    }

    public function testControllersAndMiddlewareByClassComeFromTheContainerWhenDeclared(): void
    {
        RoutesTestController::$made = 0;
        $container = new Container([RoutesTestGreeting::class => new RoutesTestGreeting('hello')]);
        $this->serve(static function (Routes $routes): void {
            $routes->group(middleware: [RoutesTestMiddleware::class], routes: static function (Routes $routes): void {
                $routes->get('/hi/{name}', [RoutesTestController::class, 'hi']);
                $routes->get('/bye', [RoutesTestController::class, 'bye']);
                $routes->get('/wrong', [RoutesTestController::class, 'wrong']);
            });
        }, $container);
        self::assertSame(1, RoutesTestController::$made, 'a controller is made at declaration, once, and shared like any service');

        $hi = $this->request('GET', '/hi/ada');
        self::assertSame('hello ada', $hi->getBody()->buffer(), 'the controller\'s dependencies come from the container');
        self::assertSame('by class', $hi->getHeader('x-middleware'));
        self::assertSame('bye', $this->send('GET', '/bye'));
        self::assertSame(500, $this->request('GET', '/wrong')->getStatus(), 'a controller that returns no response is an error');
        $failed = $this->logs->getRecords()[0]->context['exception'] ?? null;
        self::assertInstanceOf(\UnexpectedValueException::class, $failed);
        self::assertSame(RoutesTestController::class . '::wrong() returned string, not a Response', $failed->getMessage());
        self::assertSame(1, RoutesTestController::$made, 'requests make no more controllers');
    }

    public function testMistakesShowWhenDeclared(): void
    {
        $routes = new Routes(new HttpServer(new Logger('test', [new MemoryHandler()])), new Container([RoutesTestGreeting::class => new RoutesTestGreeting('hello')]));
        // called by reflection: these arguments are wrong on purpose, as a routes file that is not analysed may have them
        $refused = static function (string $method, array $arguments, string $message) use ($routes): void {
            try {
                (new \ReflectionMethod($routes, $method))->invokeArgs($routes, $arguments);
                self::fail("refused: {$message}");
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        };

        $refused('get', ['/a', [RoutesTestController::class, 'missing']], RoutesTestController::class . ' has no public method missing()');
        $refused('get', ['/a', [RoutesTestController::class, 'hidden']], RoutesTestController::class . ' has no public method hidden()');
        $refused('get', ['/b', [RoutesTestController::class]], "a controller is written [Class::class, 'method']");
        $refused('get', ['/c', ['x' => RoutesTestController::class, 'y' => 'hi']], "a controller is written [Class::class, 'method']");
        $refused('match', [[], '/d', static fn(): Response => new Response()], 'a route needs at least one method');
        $refused('middleware', [RoutesTestGreeting::class], RoutesTestGreeting::class . ' is not a middleware');
        $refused('group', [static function (): void {}, '', [RoutesTestGreeting::class]], RoutesTestGreeting::class . ' is not a middleware');
    }

    /** @param \Closure(Routes): void $declare */
    private function serve(\Closure $declare, Container $container = new Container()): HttpServer
    {
        $server = new HttpServer(new Logger('test', [$this->logs]));
        $declare(new Routes($server, $container));
        $server->expose('127.0.0.1:0');
        $server->start();
        $this->server = $server;
        $this->base = 'http://' . $server->addresses()[0];

        return $server;
    }

    private function request(string $method, string $path): ClientResponse
    {
        return $this->client->request(new ClientRequest($this->base . $path, $method));
    }

    private function send(string $method, string $path): string
    {
        $response = $this->request($method, $path);
        self::assertSame(200, $response->getStatus(), "{$method} {$path}");

        return $response->getBody()->buffer();
    }

    private static function tag(string $name): Middleware
    {
        return new readonly class ($name) implements Middleware {
            public function __construct(private string $name) {}

            public function handleRequest(Request $request, RequestHandler $requestHandler): Response
            {
                $response = $requestHandler->handleRequest($request);
                $response->addHeader('x-back', $this->name);

                return $response;
            }
        };
    }
}

final readonly class RoutesTestGreeting
{
    public function __construct(public string $word) {}
}

final class RoutesTestController
{
    public static int $made = 0;

    public function __construct(private readonly RoutesTestGreeting $greeting)
    {
        ++self::$made;
    }

    public function hi(Request $request): Response
    {
        return new Response(body: $this->greeting->word . ' ' . Router::parameters($request)['name']);
    }

    public function bye(): Response
    {
        return new Response(body: $this->hidden());
    }

    public function wrong(): string
    {
        return 'not a response';
    }

    private function hidden(): string
    {
        return 'bye';
    }
}

final class RoutesTestMiddleware implements Middleware
{
    public function handleRequest(Request $request, RequestHandler $requestHandler): Response
    {
        $response = $requestHandler->handleRequest($request);
        $response->setHeader('x-middleware', 'by class');

        return $response;
    }
}
