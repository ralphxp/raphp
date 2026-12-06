<?php

declare(strict_types=1);

namespace App;

use Psr\Container\ContainerInterface;

use function Raphp\Async\delay;

use Raphp\Core\App;
use Raphp\Core\Kernel;
use Raphp\Http\Client\Request;
use Raphp\Http\HttpClient;

/**
 * `raphp metrics-check` of the health and metrics test (P11.7): serves on a free port, waits until ready, sends a
 * known load, prints a JSON report with the metrics page.
 */
final class MetricsCheck
{
    /** @param list<string> $arguments */
    public static function run(App $app, array $arguments): int
    {
        return $app->serve('127.0.0.1:0', static function (string $address, Kernel $kernel, ContainerInterface $container): void {
            $client = new HttpClient();
            $get = static function (string $path, string $method = 'GET') use ($client, $address): array {
                $response = $client->request(new Request("http://{$address}{$path}", $method));

                return [$response->getStatus(), $response->getBody()->buffer()];
            };
            $report = ['live' => $get('/health'), 'readyAtFirst' => $get('/health/ready')[0]];
            $deadline = microtime(true) + 20;
            $report['ready'] = null;
            do {
                $ready = $get('/health/ready');
                if ($ready[0] === 200) {
                    $report['ready'] ??= $ready; // the first: one ready member in each pool is enough
                }
                if (str_contains($ready[1], '"ready":2')) {
                    break; // both, so that the metrics' counts are known
                }
                delay(0.05);
            } while (microtime(true) < $deadline);
            $report['readyBoth'] = $ready;

            for ($i = 0; $i < 7; $i++) {
                $get('/');
            }
            foreach (['ada', 'bo', 'cy'] as $name) {
                $get("/hello/{$name}");
            }
            $get('/no/such/page');
            $get('/nor/this');
            $get('/', 'POST');
            $report['metrics'] = $get('/metrics');

            fwrite(STDOUT, json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            $kernel->stop(0);
        });
    }
}
