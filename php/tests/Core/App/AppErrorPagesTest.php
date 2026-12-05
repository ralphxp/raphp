<?php

declare(strict_types=1);

namespace Raphp\Tests\Core\App;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Raphp\Core\App;
use Raphp\Core\App\Launcher;
use Raphp\Core\App\NewProject;
use Raphp\Core\Kernel;
use Raphp\Http\Client\Request;
use Raphp\Http\HttpClient;

/**
 * The template's error pages (plan P11.4): an application made by `raphp new` answers a path with no route with its
 * `resources/errors/404.php`, and an exception with its `500.php`, the details only when `APP_DEBUG` is true.
 */
final class AppErrorPagesTest extends TestCase
{
    private string $folder = '';

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/raphp-errors-' . bin2hex(random_bytes(4));
        (new NewProject())->create('web', $this->folder);
        $routes = (string) file_get_contents("{$this->folder}/routes/web.php");
        $routes = str_replace("    \$routes->get('/', ", "    \$routes->get('/boom', static fn(): Response => throw new RuntimeException('the cause'));\n    \$routes->get('/', ", $routes);
        file_put_contents("{$this->folder}/routes/web.php", $routes);
    }

    protected function tearDown(): void
    {
        putenv('APP_DEBUG');
        exec('rm -rf ' . escapeshellarg($this->folder));
    }

    public function testTheTemplatesPagesWithoutDebug(): void
    {
        $seen = $this->ask(['/nowhere' => 'text/html', '/boom' => 'text/html', '/boom ' => 'application/json']);

        self::assertSame(404, $seen['/nowhere'][0]);
        self::assertStringContainsString('<h1>Not found</h1>', $seen['/nowhere'][1], 'the template\'s 404.php');
        self::assertSame(500, $seen['/boom'][0]);
        self::assertStringContainsString('<h1>Something went wrong</h1>', $seen['/boom'][1], 'the template\'s 500.php');
        self::assertStringNotContainsString('the cause', $seen['/boom'][1]);
        self::assertStringNotContainsString('RuntimeException', $seen['/boom'][1]);
        self::assertSame(500, $seen['/boom '][0]);
        self::assertStringStartsWith('{"error":{"status":500,"message":"Internal Server Error","request_id":"', $seen['/boom '][1], 'a JSON client gets JSON');
    }

    public function testDebugShowsTheException(): void
    {
        putenv('APP_DEBUG=true');
        $seen = $this->ask(['/boom' => 'text/html']);

        self::assertSame(500, $seen['/boom'][0]);
        self::assertStringContainsString('<h2>RuntimeException</h2>', $seen['/boom'][1]);
        self::assertStringContainsString('<p>the cause</p>', $seen['/boom'][1]);
    }

    /**
     * @param array<string, string> $paths path (a trailing space to ask it twice) => Accept
     *
     * @return array<string, array{int, string}>
     */
    private function ask(array $paths): array
    {
        $app = (new Launcher())->load($this->folder);
        self::assertInstanceOf(App::class, $app);
        $seen = [];
        $code = $app->serve('127.0.0.1:0', static function (string $address, Kernel $kernel) use ($paths, &$seen): void {
            $client = new HttpClient();
            foreach ($paths as $path => $accept) {
                $request = new Request('http://' . $address . rtrim($path));
                $request->setHeader('accept', $accept);
                $response = $client->request($request);
                $seen[$path] = [$response->getStatus(), $response->getBody()->buffer()];
            }
            $kernel->stop(0);
        }, new NullLogger());
        self::assertSame(0, $code);

        return $seen;
    }
}
