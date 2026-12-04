<?php

/**
 * The HTTP soak of plan P7.2: the server's memory under 50,000 requests at 100 concurrent, held to the budget of
 * P2.13 (docs/BENCHMARKS.md): after a warm-up, at most 4 MiB more resident memory and 256 KiB more
 * memory_get_usage(). The load comes from another process (tools/bench/http-load.php), so that only the server's
 * memory is measured. Exit code 1 if the budget is exceeded or a request failed.
 *
 * `--web` (Checkpoint 9) puts the web layer in front of the same routes: `RequestTracing` (a span line per request,
 * written through `LoggerFactory`'s logger to /dev/null), `Sessions` over a store of at most 2,000 sessions, and `CsrfProtection`.
 * Every `GET /hello` comes from a new browser (the load client keeps no cookies): it starts a session and takes a
 * CSRF token, so the store fills during the warm-up and then drops its oldest. `POST /echo` is exempt from the CSRF
 * check (the client sends no token) but still passes through every middleware.
 *
 *   php tools/bench/http-soak.php [--requests=N] [--web]
 */

declare(strict_types=1);

use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Core\Logging\NullHandler;
use Raphp\Http\CsrfProtection;
use Raphp\Http\HttpServer;
use Raphp\Http\MemorySessionStorage;
use Raphp\Http\RequestTracing;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Http\ServerLimits;
use Raphp\Http\Session;
use Raphp\Http\Sessions;
use Raphp\Process\ProcessRunner;
use Raphp\Tracing\Tracer;
use Revolt\EventLoop;

require __DIR__ . '/../../vendor/autoload.php';

const TOLERANCE_RSS_KIB = 4 * 1024;
const TOLERANCE_USAGE_BYTES = 256 * 1024;

$total = 50_000;
$web = false;
foreach (array_slice($argv ?? [], 1) as $argument) {
    if (preg_match('/\A--requests=([1-9][0-9]{0,7})\z/', $argument, $match) === 1) {
        $total = (int) $match[1];
    } elseif ($argument === '--web') {
        $web = true;
    } else {
        fwrite(STDERR, "usage: http-soak.php [--requests=N] [--web]\n");

        exit(2);
    }
}
$warmup = max(1_000, intdiv($total, 10));
$measured = $total - $warmup;

/** @return array{rss: int, anon: int, usage: int} */
function httpSample(): array
{
    gc_collect_cycles();
    $status = (string) file_get_contents('/proc/self/status');
    preg_match('/^VmRSS:\s+(\d+) kB/m', $status, $rss);
    preg_match('/^RssAnon:\s+(\d+) kB/m', $status, $anon);

    return ['rss' => (int) ($rss[1] ?? 0), 'anon' => (int) ($anon[1] ?? 0), 'usage' => memory_get_usage(false)];
}

$logger = new Logger('soak', [new NullHandler()]);
$server = new HttpServer($logger, new ServerLimits(compression: false));
if ($web) {
    // every span line is formatted and written, as in production, to /dev/null
    $traced = (new LoggerFactory())->create(LogLevel::Info, '/dev/null', 'soak');
    $server->addMiddleware(new RequestTracing(new Tracer($traced)));
    $server->addMiddleware(new Sessions(new MemorySessionStorage(maxSessions: 2_000)));
    $server->addMiddleware(new CsrfProtection(exempt: static fn(Request $request): bool => $request->getUri()->getPath() === '/echo'));
    $server->route('GET', '/hello', static function (Request $request): Response {
        $visits = Session::of($request)->get('visits', 0);
        Session::of($request)->set('visits', (is_int($visits) ? $visits : 0) + 1);

        return new Response(headers: ['content-type' => 'application/json'], body: '{"hello":"world","csrf":"' . CsrfProtection::token($request) . '"}');
    });
} else {
    $server->route('GET', '/hello', static fn(): Response => new Response(headers: ['content-type' => 'application/json'], body: '{"hello":"world"}'));
}
$server->route('POST', '/echo', static fn(Request $request): Response => new Response(body: $request->getBody()->buffer()));
$server->expose('127.0.0.1:0');
$report = [];
$failed = false;

EventLoop::queue(static function () use ($server, $warmup, $measured, $web, &$report, &$failed): void {
    $server->start();
    $base = 'http://' . $server->addresses()[0];
    $runner = new ProcessRunner();
    $load = static function (int $count) use ($runner, $base): array {
        $result = $runner->run([PHP_BINARY, __DIR__ . '/http-load.php', $base, (string) $count, '100'], timeout: 600.0);
        $decoded = json_decode(trim($result->stdout), true);

        return is_array($decoded) ? $decoded + ['exit' => $result->exitCode] : ['exit' => $result->exitCode, 'stderr' => $result->stderr];
    };

    $boot = httpSample();
    $first = $load($warmup);
    $before = httpSample();
    $second = $load($measured);
    $after = httpSample();
    $server->stop();

    $growth = ['resident' => $after['rss'] - $before['rss'], 'private resident' => $after['anon'] - $before['anon'], 'memory_get_usage' => $after['usage'] - $before['usage']];
    $failed = ($first['exit'] ?? 1) !== 0 || ($second['exit'] ?? 1) !== 0
        || $growth['resident'] > TOLERANCE_RSS_KIB || $growth['private resident'] > TOLERANCE_RSS_KIB || $growth['memory_get_usage'] > TOLERANCE_USAGE_BYTES;
    $report = ['mode' => $web ? 'web layer (tracing, sessions at most 2,000, CSRF)' : 'bare server', 'warm-up' => $first, 'measured' => $second, 'server boot' => $boot, 'before' => $before, 'after' => $after, 'growth' => $growth, 'tolerance' => ['resident KiB' => TOLERANCE_RSS_KIB, 'memory_get_usage bytes' => TOLERANCE_USAGE_BYTES], 'verdict' => $failed ? 'FAIL' : 'pass'];
});
EventLoop::run();

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";

exit($failed ? 1 : 0);
