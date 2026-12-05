<?php

declare(strict_types=1);

namespace Raphp\Http;

use Closure;
use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use Raphp\Http\Server\ClosureRequestHandler;
use Raphp\Http\Server\Middleware;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;

use function Raphp\Http\Server\stackMiddleware;

/**
 * Where an application's routes are declared (D99): what `routes/web.php` is given. It adds to an
 * {@see HttpServer}'s router, with what the router alone does not have: groups with a path prefix, middleware of
 * their own and a name prefix, and controllers written as `[Class::class, 'method']`, made by the container.
 *
 * ```php
 * return static function (Routes $routes): void {
 *     $routes->get('/', [HomeController::class, 'index'], name: 'home');
 *     $routes->group(prefix: '/notes', middleware: [RequireLogin::class], name: 'notes.', routes: static function (Routes $notes): void {
 *         $notes->get('', [NoteController::class, 'list'], name: 'list');        // GET /notes, "notes.list"
 *         $notes->post('/{id}', [NoteController::class, 'save'], name: 'save');  // POST /notes/{id}
 *     });
 * };
 * ```
 *
 * A route's middleware runs inside the server's own (added with {@see HttpServer::addMiddleware()} or
 * {@see self::middleware()}), the group's outermost first. A middleware or a controller given by its class is taken
 * from the container when the route is declared, so a mistake shows at start rather than at the first request; like
 * any service it is made once and shared, so it keeps no state of one request.
 * Raphp keeps no global state: there is no static `Route::` facade, only the registrar each file is given.
 */
final class Routes
{
    /**
     * @param list<Middleware> $middleware the middleware of the groups this registrar is inside, outermost first
     */
    public function __construct(
        private readonly HttpServer $server,
        private readonly ContainerInterface $container,
        private readonly string $prefix = '',
        private readonly array $middleware = [],
        private readonly string $namePrefix = '',
    ) {}

    /** @param RequestHandler|Closure(Request): Response|array{class-string, string} $handler */
    public function get(string $path, RequestHandler|Closure|array $handler, ?string $name = null): void
    {
        $this->add(['GET'], $path, $handler, $name);
    }

    /** @param RequestHandler|Closure(Request): Response|array{class-string, string} $handler */
    public function post(string $path, RequestHandler|Closure|array $handler, ?string $name = null): void
    {
        $this->add(['POST'], $path, $handler, $name);
    }

    /** @param RequestHandler|Closure(Request): Response|array{class-string, string} $handler */
    public function put(string $path, RequestHandler|Closure|array $handler, ?string $name = null): void
    {
        $this->add(['PUT'], $path, $handler, $name);
    }

    /** @param RequestHandler|Closure(Request): Response|array{class-string, string} $handler */
    public function patch(string $path, RequestHandler|Closure|array $handler, ?string $name = null): void
    {
        $this->add(['PATCH'], $path, $handler, $name);
    }

    /** @param RequestHandler|Closure(Request): Response|array{class-string, string} $handler */
    public function delete(string $path, RequestHandler|Closure|array $handler, ?string $name = null): void
    {
        $this->add(['DELETE'], $path, $handler, $name);
    }

    /**
     * One handler for several methods; the name, if any, goes to the first.
     *
     * @param non-empty-list<string> $methods
     * @param RequestHandler|Closure(Request): Response|array{class-string, string} $handler
     */
    public function match(array $methods, string $path, RequestHandler|Closure|array $handler, ?string $name = null): void
    {
        $this->add($methods, $path, $handler, $name);
    }

    /**
     * Routes that share a path prefix, middleware and a name prefix. Groups nest: the prefixes add up, and an inner
     * group's middleware runs inside the outer's.
     *
     * @param Closure(self): void $routes
     * @param list<Middleware|class-string<Middleware>> $middleware
     */
    public function group(Closure $routes, string $prefix = '', array $middleware = [], string $name = ''): void
    {
        $routes(new self(
            $this->server,
            $this->container,
            $this->prefix . self::prefix($prefix),
            [...$this->middleware, ...array_map($this->middlewareOf(...), $middleware)],
            $this->namePrefix . $name,
        ));
    }

    /**
     * Middleware for every route of the server, as {@see HttpServer::addMiddleware()}; outside any group's.
     *
     * @param Middleware|class-string<Middleware> $middleware
     */
    public function middleware(Middleware|string $middleware): void
    {
        $this->server->addMiddleware($this->middlewareOf($middleware));
    }

    /**
     * @param list<string> $methods
     * @param RequestHandler|Closure(Request): Response|array{class-string, string} $handler
     */
    private function add(array $methods, string $path, RequestHandler|Closure|array $handler, ?string $name): void
    {
        if ($methods === []) {
            throw new InvalidArgumentException('a route needs at least one method');
        }
        $pattern = $this->prefix . ($path === '' ? '' : self::prefix($path));
        $pattern = $pattern === '' ? '/' : $pattern;
        $handler = stackMiddleware($this->handlerOf($handler), ...$this->middleware);
        foreach ($methods as $index => $method) {
            $this->server->route(strtoupper($method), $pattern, $handler, $index === 0 && $name !== null ? $this->namePrefix . $name : null);
        }
    }

    /**
     * Typed loosely: a routes file that is not analysed may give any array, so its shape is checked here.
     *
     * @param RequestHandler|Closure(Request): Response|array<mixed> $handler
     */
    private function handlerOf(RequestHandler|Closure|array $handler): RequestHandler
    {
        if ($handler instanceof RequestHandler) {
            return $handler;
        }
        if ($handler instanceof Closure) {
            return new ClosureRequestHandler($handler);
        }
        if (array_keys($handler) !== [0, 1] || !\is_string($handler[0]) || !\is_string($handler[1])) {
            throw new InvalidArgumentException('a controller is written [Class::class, \'method\']');
        }
        [$class, $method] = $handler;
        $controller = $this->container->get($class);
        $callable = [$controller, $method];
        if (!\is_object($controller) || !\is_callable($callable)) {
            throw new InvalidArgumentException("{$class} has no public method {$method}()");
        }

        $call = Closure::fromCallable($callable);

        return new ClosureRequestHandler(static function (Request $request) use ($call, $class, $method): Response {
            $response = $call($request);
            if (!$response instanceof Response) {
                throw new \UnexpectedValueException("{$class}::{$method}() returned " . get_debug_type($response) . ', not a Response');
            }

            return $response;
        });
    }

    /** @param Middleware|class-string<Middleware> $middleware */
    private function middlewareOf(Middleware|string $middleware): Middleware
    {
        if ($middleware instanceof Middleware) {
            return $middleware;
        }
        $made = $this->container->get($middleware);
        if (!$made instanceof Middleware) {
            throw new InvalidArgumentException("{$middleware} is not a middleware");
        }

        return $made;
    }

    /** `/notes` from `notes`, `/notes/` or `/notes`: one leading slash, none trailing. */
    private static function prefix(string $path): string
    {
        $path = trim($path, '/');

        return $path === '' ? '' : "/{$path}";
    }
}
