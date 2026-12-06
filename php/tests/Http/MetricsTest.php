<?php

declare(strict_types=1);

namespace Raphp\Tests\Http;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Raphp\Http\Metrics;
use Raphp\Http\Router;
use Raphp\Http\Server\ClosureRequestHandler;
use Raphp\Http\Server\HttpErrorException;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Http\Uri;
use Raphp\Supervisor\WorkerState;
use Raphp\Tests\Support\TestClient;
use RuntimeException;

/**
 * Metrics (plan P11.7): requests counted by method, matched route and status, with the router's pattern and never
 * the path; durations in a histogram; the workers by state; the event loop's lag; Prometheus' text format; the page
 * only for this machine or a token.
 */
final class MetricsTest extends TestCase
{
    public function testRequestsAreCountedByMethodRouteAndStatus(): void
    {
        $metrics = new Metrics(buckets: [0.5, 60.0]);
        $router = new Router();
        $router->add('GET', '/notes/{id}', new ClosureRequestHandler(static fn(): Response => new Response(200)));
        $router->add('POST', '/notes', new ClosureRequestHandler(static fn(): Response => throw new HttpErrorException(422)));
        $router->add('GET', '/boom', new ClosureRequestHandler(static fn(): Response => throw new RuntimeException('broken')));

        foreach (['/notes/1', '/notes/2', '/notes/%2F'] as $path) {
            $this->send($metrics, $router, 'GET', $path);
        }
        $this->send($metrics, $router, 'HEAD', '/notes/3');
        $this->send($metrics, $router, 'POST', '/notes');
        $this->send($metrics, $router, 'GET', '/boom');
        $this->send($metrics, $router, 'GET', '/nowhere/1');
        $this->send($metrics, $router, 'GET', '/nowhere/2');
        $this->send($metrics, $router, 'PROPFIND', '/notes/1');

        $text = $metrics->text();
        self::assertStringContainsString(<<<'TEXT'
            # HELP http_requests_total Requests answered, by method, route and status.
            # TYPE http_requests_total counter
            http_requests_total{method="GET",route="/notes/{id}",status="200"} 3
            http_requests_total{method="HEAD",route="/notes/{id}",status="200"} 1
            http_requests_total{method="POST",route="/notes",status="422"} 1
            http_requests_total{method="GET",route="/boom",status="500"} 1
            http_requests_total{method="GET",route="(unmatched)",status="404"} 2
            http_requests_total{method="OTHER",route="(unmatched)",status="405"} 1

            TEXT, $text);
        self::assertStringContainsString(<<<'TEXT'
            # TYPE http_request_duration_seconds histogram
            http_request_duration_seconds_bucket{method="GET",route="/notes/{id}",le="0.5"} 3
            http_request_duration_seconds_bucket{method="GET",route="/notes/{id}",le="60"} 3
            http_request_duration_seconds_bucket{method="GET",route="/notes/{id}",le="+Inf"} 3
            TEXT, $text);
        self::assertStringContainsString("http_request_duration_seconds_count{method=\"GET\",route=\"/notes/{id}\"} 3\n", $text);
        self::assertStringContainsString("http_request_duration_seconds_count{method=\"GET\",route=\"(unmatched)\"} 2\n", $text);
        self::assertStringNotContainsString('nowhere', $text, 'never the path itself');
        self::assertStringNotContainsString('PROPFIND', $text);
    }

    public function testDurationsFallInTheirBuckets(): void
    {
        $metrics = new Metrics(buckets: [0.05, 0.5]);
        $slow = static function (float $seconds): ClosureRequestHandler {
            return new ClosureRequestHandler(static function () use ($seconds): Response {
                usleep((int) ($seconds * 1e6));

                return new Response(200);
            });
        };
        $this->send($metrics, $slow(0.0), 'GET', '/');
        $this->send($metrics, $slow(0.1), 'GET', '/');
        $this->send($metrics, $slow(0.6), 'GET', '/');

        $text = $metrics->text();
        self::assertStringContainsString("http_request_duration_seconds_bucket{method=\"GET\",route=\"(unmatched)\",le=\"0.05\"} 1\n", $text);
        self::assertStringContainsString("http_request_duration_seconds_bucket{method=\"GET\",route=\"(unmatched)\",le=\"0.5\"} 2\n", $text);
        self::assertStringContainsString("http_request_duration_seconds_bucket{method=\"GET\",route=\"(unmatched)\",le=\"+Inf\"} 3\n", $text);
        $sum = preg_match('/^http_request_duration_seconds_sum\{method="GET",route="\(unmatched\)"\} (\S+)$/m', $text, $match) === 1 ? (float) $match[1] : 0.0;
        self::assertGreaterThanOrEqual(0.7, $sum, 'the three durations added (a sleep may last longer, never shorter)');
    }

    public function testWorkersByStateAndTheLoopsLag(): void
    {
        $metrics = new Metrics(static fn(): array => [
            'db' => ['db-1' => WorkerState::Ready, 'db-2' => WorkerState::Ready, 'db-3' => WorkerState::Crashed],
            'images' => ['images-1' => WorkerState::Starting],
        ]);
        $metrics->observeLag(0.0005);
        $metrics->observeLag(0.05);  // on a bound: in its bucket
        $metrics->observeLag(2.0);

        $text = $metrics->text();
        self::assertStringContainsString("raphp_workers{pool=\"db\",state=\"ready\"} 2\nraphp_workers{pool=\"db\",state=\"draining\"} 0\nraphp_workers{pool=\"db\",state=\"crashed\"} 1\n", $text);
        self::assertStringContainsString("raphp_workers{pool=\"images\",state=\"starting\"} 1\n", $text);
        self::assertSame(\count(WorkerState::cases()) * 2, substr_count($text, "\nraphp_workers{"), 'every state of every pool, 0 or more');
        self::assertStringContainsString(<<<'TEXT'
            # TYPE raphp_event_loop_lag_seconds histogram
            raphp_event_loop_lag_seconds_bucket{le="0.001"} 1
            raphp_event_loop_lag_seconds_bucket{le="0.005"} 1
            raphp_event_loop_lag_seconds_bucket{le="0.01"} 1
            raphp_event_loop_lag_seconds_bucket{le="0.025"} 1
            raphp_event_loop_lag_seconds_bucket{le="0.05"} 2
            raphp_event_loop_lag_seconds_bucket{le="0.1"} 2
            raphp_event_loop_lag_seconds_bucket{le="0.25"} 2
            raphp_event_loop_lag_seconds_bucket{le="0.5"} 2
            raphp_event_loop_lag_seconds_bucket{le="1"} 2
            raphp_event_loop_lag_seconds_bucket{le="+Inf"} 3
            raphp_event_loop_lag_seconds_sum 2.0505
            raphp_event_loop_lag_seconds_count 3

            TEXT, $text);
        self::assertMatchesRegularExpression('/^raphp_php_memory_bytes [1-9]\d+$/m', $text);
        self::assertMatchesRegularExpression('/^process_start_time_seconds 1\d{9}\.\d+$/m', $text);
        self::assertStringNotContainsString('raphp_workers', (new Metrics())->text(), 'no workers given: none shown');
    }

    #[Group('timing')] // F128: on a runner with coarse timers this measures the runner
    public function testTheLoopsLagIsMeasuredByATimer(): void
    {
        $metrics = new Metrics();
        $metrics->start();
        $metrics->start(); // once
        \Raphp\Async\delay(0.6);  // a tick at 0.5, on time; the next is due at 1.0
        usleep(800_000);            // holds the loop until 1.4: that tick is 0.4 s late
        \Raphp\Async\delay(0.4);  // the next is due at 1.9: stopped before
        $metrics->stop();
        $metrics->stop();
        $text = $metrics->text();
        \Raphp\Async\delay(0.6);

        self::assertMatchesRegularExpression('/^raphp_event_loop_lag_seconds_count [123]$/m', $text);
        $lag = preg_match('/^raphp_event_loop_lag_seconds_sum (\S+)$/m', $text, $sum) === 1 ? (float) $sum[1] : 0.0;
        self::assertGreaterThan(0.25, $lag, 'the hold was seen');
        self::assertLessThan(0.75, $lag, 'each tick measured from when it was due, not from the first');
        self::assertSame($text, $metrics->text(), 'stopped: no more ticks');
    }

    public function testLabelValuesAreEscaped(): void
    {
        $metrics = new Metrics(static fn(): array => ["po\"ol\\\n" => ['x' => WorkerState::Ready]]);

        self::assertStringContainsString('raphp_workers{pool="po\"ol\\\\\n",state="ready"} 1', $metrics->text());
    }

    public function testThePageIsForThisMachineOrATokenBearer(): void
    {
        $metrics = new Metrics();
        $local = $metrics->endpoint();
        $page = $local($this->request('GET', '/metrics', '127.0.0.1'));
        self::assertSame(200, $page->getStatus());
        self::assertSame('text/plain; version=0.0.4; charset=utf-8', $page->getHeader('content-type'));
        self::assertSame('no-store', $page->getHeader('cache-control'));
        self::assertStringStartsWith('# HELP http_requests_total', $page->getBody()->read() ?? '');
        self::assertSame(200, $local($this->request('GET', '/metrics', '::1'))->getStatus());
        $refused = $local($this->request('GET', '/metrics', '192.0.2.10'));
        self::assertSame(403, $refused->getStatus());
        self::assertStringContainsString('METRICS_TOKEN', $refused->getBody()->read() ?? '');

        $guarded = $metrics->endpoint('s3cret');
        self::assertSame(200, $guarded($this->request('GET', '/metrics', '192.0.2.10', ['authorization' => 'Bearer s3cret']))->getStatus());
        foreach ([[], ['authorization' => 'Bearer wrong'], ['authorization' => 's3cret'], ['authorization' => 'bearer s3cret']] as $headers) {
            $answer = $guarded($this->request('GET', '/metrics', '127.0.0.1', $headers));
            self::assertSame(401, $answer->getStatus(), 'a token is needed, even from this machine');
            self::assertSame('Bearer', $answer->getHeader('www-authenticate'));
        }
        self::assertSame(200, $metrics->endpoint('')($this->request('GET', '/metrics', '127.0.0.1'))->getStatus(), 'an empty token is none');
    }

    public function testBucketsRise(): void
    {
        foreach ([[], [0.0], [-1.0], [0.5, 0.5], [1.0, 0.5]] as $buckets) {
            try {
                new Metrics(buckets: $buckets);
                self::fail('accepted ' . json_encode($buckets));
            } catch (InvalidArgumentException) {
            }
        }
        self::assertStringContainsString('le="0.001"', (new Metrics(buckets: [0.001]))->text());
    }

    /** @param array<non-empty-string, string> $headers */
    private function request(string $method, string $path, string $ip = '127.0.0.1', array $headers = []): Request
    {
        /** @var non-empty-string $method */
        return new Request(TestClient::make($ip), $method, Uri::parse("http://example.org{$path}"), $headers);
    }

    private function send(Metrics $metrics, \Raphp\Http\Server\RequestHandler $handler, string $method, string $path): void
    {
        try {
            $metrics->handleRequest($this->request($method, $path), $handler);
        } catch (\Throwable) {
            // the server's boundary would answer it: counted all the same
        }
    }
}
