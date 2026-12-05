<?php

declare(strict_types=1);

namespace Raphp\Examples\DocsSite;

use Psr\Log\LoggerInterface;
use Raphp\Error\ApplicationException;
use Raphp\Error\RequestTimeoutException;
use Raphp\Error\RpcException;
use Raphp\Error\WorkerCrashedException;
use Raphp\Error\WorkerUnavailableException;
use Raphp\Http\HttpServer;
use Raphp\Http\HttpStatus;
use Raphp\Http\Router;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Supervisor\Supervisor;

/**
 * The master's side of the site: the routes. Pages and the search index come from the worker; the two assets are read
 * once, before the server starts, so no request reads a file in the master.
 *
 *   GET /                           -> 302 to the first page of the site
 *   GET /{page}.html                a page at the top (FRAMEWORK.html)
 *   GET /{section}/{page}.html      a page in a section (guide/runtime.html, api/Rpc.html)
 *   GET /assets/{name}              style.css, search.js
 *   GET /search-index.js            what the search looks through (a script, so that an exported copy works
 *                                   from the disk too, where a page cannot fetch a file)
 */
final readonly class Site
{
    /** @param array<string, array{body: string, type: string}> $assets by name */
    public function __construct(
        private Supervisor $supervisor,
        private array $assets,
        private LoggerInterface $logger,
        private float $timeout = 10.0,
    ) {}

    /**
     * The assets of `$folder` (style.css and search.js), read now.
     *
     * @return array<string, array{body: string, type: string}>
     */
    public static function assets(string $folder): array
    {
        $types = ['css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8'];
        $assets = [];
        $names = scandir($folder); // not glob(): it does not look inside a phar
        foreach ($names === false ? [] : $names as $name) {
            $type = $types[pathinfo($name, PATHINFO_EXTENSION)] ?? null;
            if ($type !== null && is_file("{$folder}/{$name}")) {
                $assets[$name] = ['body' => (string) file_get_contents("{$folder}/{$name}"), 'type' => $type];
            }
        }

        return $assets;
    }

    public function routes(HttpServer $server): void
    {
        $server->route('GET', '/', $this->home(...));
        $server->route('GET', '/assets/{name}', $this->asset(...));
        $server->route('GET', '/search-index.js', $this->index(...));
        $server->route('GET', '/{page}', $this->page(...));
        $server->route('GET', '/{section}/{page}', $this->page(...));
    }

    public function page(Request $request): Response
    {
        $parameters = Router::parameters($request);
        $page = $parameters['page'] ?? '';
        $section = $parameters['section'] ?? null;

        // Any address goes to the worker, which answers only those in its list of pages (E_APP_NOT_FOUND otherwise).
        return $this->fromWorker('docs.page', ['address' => ($section === null ? '' : "{$section}/") . $page], 'text/html; charset=utf-8');
    }

    public function home(): Response
    {
        try {
            $addresses = $this->supervisor->call(DocsService::WORKER, 'docs.addresses', [], $this->timeout);
        } catch (RpcException $error) {
            return $this->failed(HttpStatus::SERVICE_UNAVAILABLE, 'docs.addresses', $error);
        }
        $first = is_array($addresses) ? ($addresses[0] ?? null) : null;

        return is_string($first) ? new Response(HttpStatus::FOUND, ['location' => '/' . $first]) : self::notFound();
    }

    public function index(): Response
    {
        return $this->fromWorker('docs.index', [], 'text/javascript; charset=utf-8');
    }

    public function asset(Request $request): Response
    {
        $asset = $this->assets[Router::parameters($request)['name'] ?? ''] ?? null;
        if ($asset === null) {
            return self::notFound();
        }

        return new Response(HttpStatus::OK, ['content-type' => $asset['type'], 'cache-control' => 'no-cache', 'x-content-type-options' => 'nosniff'], $asset['body']);
    }

    /** @param array<string, mixed> $params */
    private function fromWorker(string $method, array $params, string $type): Response
    {
        try {
            $body = $this->supervisor->call(DocsService::WORKER, $method, $params, $this->timeout);
        } catch (ApplicationException $error) {
            if ($error->wireCode() === DocsService::NOT_FOUND) {
                return self::notFound();
            }

            return $this->failed(HttpStatus::INTERNAL_SERVER_ERROR, $method, $error);
        } catch (WorkerCrashedException|WorkerUnavailableException $error) {
            return $this->failed(HttpStatus::SERVICE_UNAVAILABLE, $method, $error);
        } catch (RequestTimeoutException $error) {
            return $this->failed(HttpStatus::GATEWAY_TIMEOUT, $method, $error);
        } catch (RpcException $error) {
            return $this->failed(HttpStatus::INTERNAL_SERVER_ERROR, $method, $error);
        }

        return new Response(HttpStatus::OK, [
            'content-type' => $type,
            'cache-control' => 'no-cache',
            'x-content-type-options' => 'nosniff',
            'content-security-policy' => "default-src 'self'; style-src 'self'; script-src 'self'; img-src 'self' data:",
        ], $method === 'docs.index' ? self::indexScript($body) : (is_string($body) ? $body : ''));
    }

    /** The search index as a script: it sets `window.raphpSearchIndex`, which search.js reads. */
    public static function indexScript(mixed $json): string
    {
        return 'window.raphpSearchIndex = ' . (is_string($json) ? $json : '[]') . ";\n";
    }

    private function failed(int $status, string $method, RpcException $error): Response
    {
        $this->logger->warning("{$method} failed: {$error->getMessage()}", ['code' => $error->wireCode()]);

        return new Response($status, ['content-type' => 'text/plain; charset=utf-8'], "The page cannot be shown now; try again.\n");
    }

    private static function notFound(): Response
    {
        return new Response(HttpStatus::NOT_FOUND, ['content-type' => 'text/plain; charset=utf-8'], "Not found\n");
    }
}
