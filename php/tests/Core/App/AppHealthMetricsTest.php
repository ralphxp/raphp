<?php

declare(strict_types=1);

namespace Raphp\Tests\Core\App;

use PHPUnit\Framework\TestCase;
use Raphp\Core\App\NewProject;
use Raphp\Tests\Support\ChildProcess;

/**
 * Health and metrics in an application made by `raphp new` (plan P11.7), run by `bin/raphp` with a pool of two
 * workers: live at once, ready once the workers are, and the metrics count exactly the load that was sent.
 */
final class AppHealthMetricsTest extends TestCase
{
    private const string RAPHP = __DIR__ . '/../../../../bin/raphp';

    private string $folder = '';

    protected function tearDown(): void
    {
        if ($this->folder !== '' && is_dir($this->folder)) {
            exec('rm -rf ' . escapeshellarg($this->folder));
        }
    }

    public function testTheTemplatesHealthAndMetricsUnderAKnownLoad(): void
    {
        $this->folder = sys_get_temp_dir() . '/raphp-metrics-app-' . bin2hex(random_bytes(4));
        (new NewProject())->create('web', $this->folder);
        $bootstrap = (string) file_get_contents("{$this->folder}/bootstrap/app.php");
        self::assertStringContainsString("    ->withHealth()\n    ->withMetrics()\n", $bootstrap, 'the template turns them on');
        $bootstrap = str_replace('    ->create();', <<<'PHP'
                ->withWorkers(new Raphp\Core\App\AppWorker('echo', static function (Raphp\Rpc\HandlerRegistry $handlers): void {
                    $handlers->register('echo', static fn(Raphp\Rpc\RpcRequest $request): array => $request->params);
                }, pool: 2))
                ->withCommand('metrics-check', 'send a known load, print the metrics', \App\MetricsCheck::run(...))
                ->create();
            PHP, $bootstrap);
        file_put_contents("{$this->folder}/bootstrap/app.php", $bootstrap);
        copy(__DIR__ . '/../../Fixtures/metrics-app/MetricsCheck.php', "{$this->folder}/app/MetricsCheck.php");

        $result = (new ChildProcess())->run(self::RAPHP, ['metrics-check', "--app={$this->folder}"], timeout: 60.0, readyMarker: '');
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        $report = json_decode(trim($result->stdout), true);
        self::assertIsArray($report, $result->stdout);

        self::assertSame([200, "{\"status\":\"live\"}\n"], $report['live']);
        self::assertContains($report['readyAtFirst'], [200, 503]);
        self::assertIsArray($report['ready']);
        self::assertSame(200, $report['ready'][0]);
        self::assertIsString($report['ready'][1]);
        self::assertMatchesRegularExpression('/\A\{"status":"ready","workers":\{"echo":\{"ready":[12],"members":2\}\}\}\n\z/', $report['ready'][1], 'ready with one member of the pool ready, or both');
        self::assertSame([200, "{\"status\":\"ready\",\"workers\":{\"echo\":{\"ready\":2,\"members\":2}}}\n"], $report['readyBoth']);
        self::assertIsArray($report['metrics']);
        self::assertSame(200, $report['metrics'][0], 'from this machine, without a token');
        $metrics = $report['metrics'][1];
        self::assertIsString($metrics);
        foreach ([
            'http_requests_total{method="GET",route="/",status="200"} 7',
            'http_requests_total{method="GET",route="/hello/{name}",status="200"} 3',
            'http_requests_total{method="GET",route="(unmatched)",status="404"} 2',
            'http_requests_total{method="POST",route="(unmatched)",status="405"} 1',
            'http_requests_total{method="GET",route="/health",status="200"} 1',
            'http_request_duration_seconds_count{method="GET",route="/"} 7',
            'http_request_duration_seconds_bucket{method="GET",route="/hello/{name}",le="+Inf"} 3',
            'raphp_workers{pool="echo",state="ready"} 2',
            'raphp_workers{pool="echo",state="crashed"} 0',
        ] as $line) {
            self::assertStringContainsString("\n{$line}\n", $metrics);
        }
        self::assertMatchesRegularExpression('/^http_requests_total\{method="GET",route="\/health\/ready",status="200"\} [1-9]\d*$/m', $metrics);
        self::assertMatchesRegularExpression('/^raphp_event_loop_lag_seconds_count \d+$/m', $metrics);
        self::assertStringNotContainsString('/metrics"', $metrics, 'the page being made is counted after it');
        self::assertStringNotContainsString('ERROR', $result->stderr);
    }
}
