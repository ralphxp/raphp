<?php

declare(strict_types=1);

namespace Raphp\Tests\Tracing;

use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request as ClientRequest;
use PHPUnit\Framework\Attributes\Group;
use Raphp\Async\TimeoutCancellation;
use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\LogRecord;
use Raphp\Core\Logging\MemoryHandler;
use Raphp\Http\HttpServer;
use Raphp\Http\RequestTracing;
use Raphp\Http\Server\ClosureRequestHandler;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Http\Uri;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\TestClient;
use Raphp\Tests\Support\WorkerFixture;
use Raphp\Tracing\TraceProcessor;
use Raphp\Tracing\Tracer;

/**
 * A trace per request (plan P9.7): its id in the response and in every log line, headers trusted only when asked,
 * and one request that calls a worker showing the same trace id in the master's and the worker's log lines.
 */
final class RequestTracingTest extends AsyncTestCase
{
    private MemoryHandler $logs;

    private Logger $logger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logs = new MemoryHandler();
        $this->logger = new Logger('master', [$this->logs], [new TraceProcessor()]);
    }

    public function testEachRequestGetsAnIdAndASpan(): void
    {
        $tracing = new RequestTracing(new Tracer($this->logger));
        $response = $tracing->handleRequest($this->request('/users/42?secret=x', ['x-request-id' => 'forged']), new ClosureRequestHandler(function (): Response {
            $this->logger->info('handling');

            return new Response(201, body: (string) RequestTracing::id());
        }));

        $id = $response->getHeader('x-request-id');
        self::assertIsString($id);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $id, 'an untrusted header is not taken');
        self::assertSame($id, \Raphp\Stream\buffer($response->getBody()));
        [$handling, $span] = $this->logs->getRecords();
        self::assertSame($id, $handling->context['trace']);
        self::assertSame('span http.request', $span->message);
        self::assertSame(['trace' => $id, 'span' => $handling->context['span'], 'parent' => null, 'status' => 'ok', 'method' => 'GET', 'path' => '/users/42', 'code' => 201], array_diff_key($span->context, ['ms' => 0]));
        self::assertNull(RequestTracing::id(), 'nothing outside the request');
    }

    public function testTrustedHeadersAreContinued(): void
    {
        $tracing = new RequestTracing(new Tracer($this->logger), trustHeaders: true);
        $handler = new ClosureRequestHandler(static fn(): Response => new Response());

        $parent = $tracing->handleRequest($this->request('/', ['traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01', 'x-request-id' => 'other']), $handler);
        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $parent->getHeader('x-request-id'), 'traceparent first');
        self::assertSame('00f067aa0ba902b7', $this->span(0)->context['parent']);

        self::assertSame('lb-123.4', $tracing->handleRequest($this->request('/', ['traceparent' => 'junk', 'x-request-id' => 'lb-123.4']), $handler)->getHeader('x-request-id'));
        self::assertNull($this->span(1)->context['parent']);

        $made = $tracing->handleRequest($this->request('/', ['x-request-id' => 'bad id; drop table']), $handler)->getHeader('x-request-id');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', (string) $made, 'an invalid id is replaced');
    }

    #[Group('slow')]
    public function testOneRequestThatCallsAWorkerHasOneTraceIdInBothProcessesLogs(): void
    {
        $supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), $this->logger), $this->logger);
        $supervisor->register(new WorkerDefinition('tracer', (new SelfCommand())->resolve(WorkerFixture::script('worker.php'))));
        $server = new HttpServer($this->logger);
        $server->addMiddleware(new RequestTracing(new Tracer($this->logger)));
        $server->route('GET', '/report', static fn(): Response => new Response(body: json_encode($supervisor->call('tracer', 'trace-log'), JSON_THROW_ON_ERROR)));
        $server->expose('127.0.0.1:0');

        try {
            $supervisor->start();
            $supervisor->awaitReady('tracer', new TimeoutCancellation(15.0));
            $server->start();
            $response = HttpClientBuilder::buildDefault()->request(new ClientRequest('http://' . $server->addresses()[0] . '/report'));
            $body = $response->getBody()->buffer();
            $id = $response->getHeader('x-request-id');
            // the worker's stderr line reaches the master's log a moment later
            $deadline = microtime(true) + 5.0;
            while ($this->workerLine() === null && microtime(true) < $deadline) {
                \Raphp\Async\delay(0.02);
            }
        } finally {
            $server->stop();
            $supervisor->stop(0.5);
        }

        self::assertSame(200, $response->getStatus());
        $seen = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($seen);
        [$workerTrace, , $workerParent] = $seen;
        $master = $this->span(0);
        self::assertSame($id, $master->context['trace']);
        self::assertSame($id, $workerTrace);
        self::assertSame($master->context['span'], $workerParent, 'the worker\'s work is a child of the request');
        $line = $this->workerLine();
        self::assertNotNull($line, 'the worker logged');
        self::assertStringContainsString("worker.INFO: worker did its part {\"trace\":\"{$id}\",", $line);
    }

    private function workerLine(): ?string
    {
        foreach ($this->logs->getRecords() as $record) {
            $line = $record->context['line'] ?? null;
            if ($record->message === 'worker output' && is_string($line) && str_contains($line, 'worker did its part')) {
                return $line;
            }
        }

        return null;
    }

    private function span(int $index): LogRecord
    {
        $spans = array_values(array_filter($this->logs->getRecords(), static fn(LogRecord $r): bool => $r->message === 'span http.request'));

        return $spans[$index];
    }

    /** @param array<non-empty-string, string> $headers */
    private function request(string $path, array $headers = []): Request
    {
        return new Request(TestClient::make(), 'GET', Uri::parse("http://example.org{$path}"), $headers);
    }
}
