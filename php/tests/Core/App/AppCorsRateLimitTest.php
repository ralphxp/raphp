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
 * CORS and a rate limit in an application made by `raphp new` (plan P11.6), over a real server: a preflight is
 * answered before routing, an allowed origin can read the answers, and a burst is cut at the limit with the
 * application's error page, which the other origin can read too.
 */
final class AppCorsRateLimitTest extends TestCase
{
    private string $folder = '';

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/raphp-cors-' . bin2hex(random_bytes(4));
        (new NewProject())->create('web', $this->folder);
        $routes = (string) file_get_contents("{$this->folder}/routes/web.php");
        $routes = str_replace("    \$routes->get('/', ", "    \$routes->middleware(new \\Raphp\\Http\\Cors(['https://app.example'], methods: ['PUT'], headers: ['content-type'], exposedHeaders: ['retry-after']));\n    \$routes->middleware(new \\Raphp\\Http\\RateLimit(limit: 3, seconds: 60));\n    \$routes->get('/', ", $routes);
        file_put_contents("{$this->folder}/routes/web.php", $routes);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->folder));
    }

    public function testAPreflightThenABurstCutAtTheLimit(): void
    {
        $app = (new Launcher())->load($this->folder);
        self::assertInstanceOf(App::class, $app);
        $seen = [];
        $code = $app->serve('127.0.0.1:0', static function (string $address, Kernel $kernel) use (&$seen): void {
            $client = new HttpClient();
            $seen[] = self::send($client, $address, 'OPTIONS', '/notes/1', ['origin' => 'https://app.example', 'access-control-request-method' => 'PUT', 'access-control-request-headers' => 'content-type']);
            for ($i = 0; $i < 4; $i++) {
                $seen[] = self::send($client, $address, 'GET', '/', ['origin' => 'https://app.example', 'accept' => 'application/json']);
            }
            $kernel->stop(0);
        }, new NullLogger());
        self::assertSame(0, $code);

        [$preflight, $first, , , $cut] = $seen;
        self::assertSame(204, $preflight[0], 'answered before the router, which has no /notes/1');
        self::assertSame(['https://app.example'], $preflight[1]['access-control-allow-origin']);
        self::assertSame(['PUT'], $preflight[1]['access-control-allow-methods']);
        self::assertSame([200, 200, 200, 429], array_map(static fn(array $answer): int => $answer[0], \array_slice($seen, 1)), '3 a minute; the preflight, answered by Cors before the limit, is not counted');
        self::assertSame(['https://app.example'], $first[1]['access-control-allow-origin']);
        self::assertSame(['60'], $cut[1]['retry-after']);
        self::assertSame(['https://app.example'], $cut[1]['access-control-allow-origin'], 'the refusal can be read by the page');
        self::assertSame(['retry-after'], $cut[1]['access-control-expose-headers']);
        self::assertStringStartsWith('{"error":{"status":429,"message":"Too many requests: try again in 60 seconds"', $cut[2], 'the error page, as JSON');
    }

    /**
     * @param array<non-empty-string, string> $headers
     *
     * @return array{int, array<string, list<string>>, string}
     */
    private static function send(HttpClient $client, string $address, string $method, string $path, array $headers): array
    {
        $request = new Request("http://{$address}{$path}", $method);
        foreach ($headers as $name => $value) {
            $request->setHeader($name, $value);
        }
        $response = $client->request($request);

        return [$response->getStatus(), $response->getHeaders(), $response->getBody()->buffer()];
    }
}
