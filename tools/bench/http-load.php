<?php

/**
 * A load client for tools/bench/http-soak.php (plan P7.2): `count` requests at `concurrency`, half GET of /hello and
 * half POST of a small body to /echo, with Raphp's client. Prints the timings as one line of JSON; exit 1 on any failure.
 *
 *   php tools/bench/http-load.php http://127.0.0.1:8080 10000 100
 */

declare(strict_types=1);

use function Raphp\Async\async;
use function Raphp\Async\await;

use Raphp\Http\Client\Request;
use Raphp\Http\ClientLimits;
use Raphp\Http\HttpClient;

require __DIR__ . '/../../vendor/autoload.php';

$base = $argv[1] ?? '';
$count = (int) ($argv[2] ?? 0);
$concurrency = (int) ($argv[3] ?? 0);
if ($base === '' || $count < 1 || $concurrency < 1) {
    fwrite(STDERR, "usage: http-load.php <base url> <count> <concurrency>\n");

    exit(2);
}

$client = new HttpClient(new ClientLimits(connectionsPerHost: max(1, $concurrency)));
$next = 0;
$failures = 0;
$latencies = [];
$started = hrtime(true);
$lanes = [];
for ($lane = 0; $lane < $concurrency; ++$lane) {
    $lanes[] = async(static function () use ($client, $base, $count, &$next, &$failures, &$latencies): void {
        while (($i = $next++) < $count) {
            $request = $i % 2 === 0 ? new Request("{$base}/hello") : new Request("{$base}/echo", 'POST', "message {$i}");
            $sent = hrtime(true);
            try {
                $response = $client->request($request);
                $body = $response->getBody()->buffer();
                if ($response->getStatus() !== 200 || $body === '') {
                    ++$failures;
                }
            } catch (Throwable) {
                ++$failures;
            }
            $latencies[] = (hrtime(true) - $sent) / 1e6;
        }
    });
}
await($lanes);
$seconds = (hrtime(true) - $started) / 1e9;
sort($latencies);
$n = count($latencies);

echo json_encode([
    'requests' => $n,
    'failures' => $failures,
    'seconds' => round($seconds, 2),
    'per_second' => round($n / $seconds),
    'p50_ms' => round($latencies[intdiv($n, 2)] ?? 0, 2),
    'p99_ms' => round($latencies[(int) floor(($n - 1) * 0.99)] ?? 0, 2),
]), "\n";

exit($failures === 0 ? 0 : 1);
