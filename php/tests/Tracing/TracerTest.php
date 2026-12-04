<?php

declare(strict_types=1);

namespace Raphp\Tests\Tracing;

use Psr\Log\LogLevel as PsrLevel;

use function Raphp\Async\async;
use function Raphp\Async\await;
use function Raphp\Async\delay;

use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Core\Logging\LogRecord;
use Raphp\Core\Logging\MemoryHandler;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tracing\Span;
use Raphp\Tracing\Trace;
use Raphp\Tracing\TraceContext;
use Raphp\Tracing\TraceProcessor;
use Raphp\Tracing\Tracer;
use RuntimeException;

/** The current context per fiber, spans written to the log, and log lines that carry the trace (plan P9.7). */
final class TracerTest extends AsyncTestCase
{
    private MemoryHandler $logs;

    private Logger $logger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logs = new MemoryHandler();
        $this->logger = new Logger('test', [$this->logs], [new TraceProcessor()]);
    }

    public function testRunSetsAndRestoresTheContext(): void
    {
        $outer = TraceContext::start();
        $inner = $outer->child();
        self::assertNull(Trace::current());

        $seen = Trace::run($outer, static function () use ($inner): array {
            $before = Trace::current();
            try {
                Trace::run($inner, static fn(): never => throw new RuntimeException('boom'));
            } catch (RuntimeException) {
            }

            return [$before, Trace::current(), Trace::run(null, static fn(): ?TraceContext => Trace::current())];
        });

        self::assertSame([$outer, $outer, null], $seen, 'restored after an exception too');
        self::assertNull(Trace::current());
    }

    public function testEachFiberHasItsOwnContextAndWrapCarriesIt(): void
    {
        $context = TraceContext::start();
        [$plain, $wrapped, $other] = Trace::run($context, static fn(): array => await([
            async(static fn(): ?TraceContext => Trace::current()),
            async(Trace::wrap(static fn(): ?TraceContext => Trace::current())),
            async(static fn(): ?TraceContext => Trace::run(TraceContext::start(), static function (): ?TraceContext {
                delay(0.01); // the first fiber's context is not this one's, even while both wait
                return Trace::current();
            })),
        ]));

        self::assertNull($plain, 'async() does not inherit');
        self::assertSame($context, $wrapped);
        self::assertInstanceOf(TraceContext::class, $other);
        self::assertNotSame($context->traceId, $other->traceId);
    }

    public function testASpanIsOneLogLineWithItsTimeAndAttributes(): void
    {
        $tracer = new Tracer($this->logger);
        $result = $tracer->span('db.query', static function (Span $span): int {
            $span->set('rows', 12);
            delay(0.02);

            return 12;
        });

        self::assertSame(12, $result);
        $record = $this->only();
        self::assertSame('span db.query', $record->message);
        self::assertSame('INFO', $record->level->name());
        self::assertIsString($record->context['trace']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $record->context['trace']);
        self::assertNull($record->context['parent'], 'outside any trace: a new trace');
        self::assertSame('ok', $record->context['status']);
        self::assertSame(12, $record->context['rows']);
        self::assertGreaterThanOrEqual(20.0, $record->context['ms']);
        self::assertLessThan(500.0, $record->context['ms']);
        self::assertNull(Trace::current());
    }

    public function testNestedSpansAndLogLinesInside(): void
    {
        $tracer = new Tracer($this->logger, PsrLevel::DEBUG);
        $tracer->span('outer', function () use ($tracer): void {
            $this->logger->info('in outer');
            $tracer->span('inner', function (Span $span): void {
                $this->logger->warning('in inner', ['trace' => 'mine']);
                $this->logger->info('also in inner');
                self::assertSame($span->context, Trace::current());
            });
        });

        $records = $this->logs->getRecords();
        self::assertSame(['in outer', 'in inner', 'also in inner', 'span inner', 'span outer'], array_map(static fn(LogRecord $r): string => $r->message, $records));
        [$inOuter, $explicit, $inInner, $inner, $outer] = $records;
        self::assertSame('DEBUG', $outer->level->name());
        self::assertSame($outer->context['trace'], $inner->context['trace']);
        self::assertSame($outer->context['span'], $inner->context['parent']);
        self::assertSame([$outer->context['trace'], $outer->context['span']], [$inOuter->context['trace'], $inOuter->context['span']]);
        self::assertSame([$inner->context['trace'], $inner->context['span']], [$inInner->context['trace'], $inInner->context['span']]);
        self::assertSame(['trace' => 'mine'], $explicit->context, 'a record that names its trace keeps it');
    }

    public function testAFailedSpanIsLoggedAndTheExceptionGoesOn(): void
    {
        $thrown = null;
        try {
            (new Tracer($this->logger))->span('risky', static function (): int {
                throw new RuntimeException('boom');
            });
        } catch (RuntimeException $exception) {
            $thrown = $exception->getMessage();
        }

        self::assertSame('boom', $thrown);
        $record = $this->only();
        self::assertSame('error', $record->context['status']);
        self::assertSame(RuntimeException::class, $record->context['error']);
    }

    public function testASpanMayContinueAGivenContext(): void
    {
        $given = TraceContext::continueWire('req-7.00f067aa0ba902b7');
        self::assertNotNull($given);
        (new Tracer($this->logger))->span('http.request', static fn(): null => null, $given);

        $record = $this->only();
        self::assertSame(['req-7', $given->spanId, '00f067aa0ba902b7'], [$record->context['trace'], $record->context['span'], $record->context['parent']]);
    }

    public function testTheFactorysLoggerWritesTheTrace(): void
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        $logger = (new LoggerFactory())->create(LogLevel::Info, $stream);
        $context = new TraceContext('req-9', '00f067aa0ba902b7');
        $logger->info('outside');
        Trace::run($context, static fn() => $logger->info('inside', ['user' => 7]));

        rewind($stream);
        $lines = explode("\n", trim((string) stream_get_contents($stream)));
        self::assertStringEndsWith('raphp.INFO: outside', $lines[0]);
        self::assertStringEndsWith('raphp.INFO: inside {"trace":"req-9","span":"00f067aa0ba902b7","user":7}', $lines[1]);
    }

    private function only(): LogRecord
    {
        $records = $this->logs->getRecords();
        self::assertCount(1, $records);

        return $records[0];
    }
}
