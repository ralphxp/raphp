<?php

declare(strict_types=1);

namespace Raphp\Tests\Core\Logging;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Log\InvalidArgumentException;
use Raphp\Core\Logging\LineLogFormatter;
use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\LogLevel;
use Raphp\Core\Logging\LogRecord;
use Raphp\Core\Logging\MemoryHandler;
use Raphp\Core\Logging\NullHandler;
use Raphp\Core\Logging\StreamHandler;
use Raphp\Tests\Support\FrozenClock;
use RuntimeException;

final class LoggerTest extends TestCase
{
    public function testRecordsBelowAHandlersLevelAreLeftOut(): void
    {
        $logs = new MemoryHandler(LogLevel::Warning);
        $logger = new Logger('test', [$logs]);

        $logger->info('quiet');
        $logger->warning('heard');
        $logger->critical('loud');

        self::assertSame(['heard', 'loud'], array_map(static fn(LogRecord $record): string => $record->message, $logs->getRecords()));
    }

    public function testEachHandlerGetsTheRecordsOfItsOwnLevel(): void
    {
        $all = new MemoryHandler();
        $errors = new MemoryHandler(LogLevel::Error);
        $logger = new Logger('test', [$all, $errors]);

        $logger->debug('a');
        $logger->error('b');

        self::assertCount(2, $all->getRecords());
        self::assertCount(1, $errors->getRecords());
    }

    public function testProcessorsRunWhenAHandlerTakesTheRecordAndNotOtherwise(): void
    {
        $calls = 0;
        $logs = new MemoryHandler(LogLevel::Info);
        $logger = new Logger('test', [$logs], [static function (LogRecord $record) use (&$calls): LogRecord {
            $calls++;

            return $record->with(['added' => true, ...$record->context]);
        }]);

        $logger->debug('skipped');
        $logger->info('kept', ['x' => 1]);

        self::assertSame(1, $calls);
        self::assertSame(['added' => true, 'x' => 1], $logs->getRecords()[0]->context);
    }

    public function testTheLevelMayBeAPsrNameInAnyCaseOrALogLevel(): void
    {
        $logs = new MemoryHandler();
        $logger = new Logger('test', [$logs]);

        $logger->log('ERROR', 'a');
        $logger->log(LogLevel::Notice, 'b');

        self::assertSame([LogLevel::Error, LogLevel::Notice], array_map(static fn(LogRecord $record): LogLevel => $record->level, $logs->getRecords()));
    }

    public function testAnUnknownLevelIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Logger('test', [new NullHandler()]))->log('loud', 'x');
    }

    public function testTimesComeFromTheClockInUtc(): void
    {
        $logs = new MemoryHandler();
        $clock = new FrozenClock(new DateTimeImmutable('2001-01-01T03:00:00+03:00'));

        (new Logger('test', [$logs], clock: $clock))->info('x');

        self::assertSame('2001-01-01T00:00:00+00:00', $logs->getRecords()[0]->datetime->format('c'));
    }

    public function testWithNameAndWithHandlersKeepTheRest(): void
    {
        $first = new MemoryHandler();
        $second = new MemoryHandler();
        $logger = new Logger('main', [$first], [static fn(LogRecord $record): LogRecord => $record->with(message: $record->message . '!')]);

        $logger->withName('worker')->info('a');
        $logger->withHandlers([$second])->info('b');

        self::assertSame('main', $logger->getName());
        self::assertSame(['worker', 'a!'], [$first->getRecords()[0]->channel, $first->getRecords()[0]->message]);
        self::assertSame(['main', 'b!'], [$second->getRecords()[0]->channel, $second->getRecords()[0]->message]);
        self::assertSame([$first], $logger->getHandlers());
    }

    public function testMemoryHandlerAnswersTheQuestionsTestsAsk(): void
    {
        $logs = new MemoryHandler();
        $logger = new Logger('test', [$logs]);
        $logger->error('card declined', ['code' => 7]);
        $logger->warning('slow');

        self::assertTrue($logs->hasErrorRecords());
        self::assertTrue($logs->hasWarningRecords());
        self::assertFalse($logs->hasInfoRecords());
        self::assertFalse($logs->hasDebugRecords());
        self::assertTrue($logs->hasErrorThatContains('declined'));
        self::assertFalse($logs->hasErrorThatContains('slow'));
        self::assertTrue($logs->hasWarningThatContains('slow'));
        self::assertFalse($logs->hasInfoThatContains('slow'));
        self::assertFalse($logs->hasDebugThatContains('slow'));
        self::assertFalse($logs->hasCriticalThatContains('declined'));
        self::assertFalse($logs->hasNoticeThatContains('slow'));
        self::assertTrue($logs->hasErrorThatPasses(static fn(LogRecord $record): bool => $record->context === ['code' => 7]));
        self::assertFalse($logs->hasWarningThatPasses(static fn(LogRecord $record): bool => $record->context !== []));

        $logs->clear();
        self::assertSame([], $logs->getRecords());
    }

    public function testTheStreamHandlerWritesFormattedLinesFromItsLevelUp(): void
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        $handler = new StreamHandler($stream, LogLevel::Notice);
        $logger = new Logger('app', [$handler], clock: new FrozenClock(new DateTimeImmutable('2001-01-01T00:00:00+00:00')));

        $logger->info('hidden');
        $logger->notice('shown');
        rewind($stream);

        self::assertSame("[2001-01-01T00:00:00.000+00:00] app.NOTICE: shown\n", stream_get_contents($stream));
        self::assertSame(LogLevel::Notice, $handler->getLevel());
    }

    public function testTheStreamHandlerAppendsToAPathItOpensOnceAndSaysWhenItCannot(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'log');
        self::assertIsString($file);
        file_put_contents($file, "earlier\n");
        $handler = new StreamHandler($file);
        (new Logger('app', [$handler]))->info('one');
        $text = (string) file_get_contents($file);
        unlink($file);
        (new Logger('app', [$handler]))->info('two'); // into the file already open, not a new one

        self::assertStringStartsWith("earlier\n[", $text);
        self::assertStringEndsWith("app.INFO: one\n", $text);
        self::assertFileDoesNotExist($file);

        $this->expectException(\UnexpectedValueException::class);
        (new Logger('app', [new StreamHandler('/nonexistent-dir/x.log')]))->info('x');
    }

    public function testHandlersCheckTheLevelThemselvesWhenGivenARecordDirectly(): void
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        $memory = new MemoryHandler(LogLevel::Error);
        $debug = new LogRecord(new DateTimeImmutable(), 'test', LogLevel::Debug, 'x');

        (new StreamHandler($stream, LogLevel::Error))->handle($debug);
        $memory->handle($debug);
        rewind($stream);

        self::assertSame('', stream_get_contents($stream));
        self::assertSame([], $memory->getRecords());
    }

    public function testTheFormatterWritesExceptionsWithTheOnesTheyWrap(): void
    {
        $inner = new RuntimeException('disk full', 28);
        $outer = new RuntimeException('cannot save', 0, $inner);
        $line = (new LineLogFormatter())->format($this->record(['exception' => $outer]));

        self::assertStringContainsString('"exception":"[object] (RuntimeException(code: 0): cannot save at ' . substr((string) json_encode(__FILE__, JSON_UNESCAPED_SLASHES), 1, -1) . ':' /* JSON-escaped: a Windows path has backslashes */, $line);
        self::assertStringContainsString(')\\n[previous exception] [object] (RuntimeException(code: 28): disk full at ', $line);
        self::assertSame(1, substr_count($line, "\n"));
    }

    public function testTheFormatterTurnsOtherValuesIntoJson(): void
    {
        $object = new \stdClass();
        $object->a = 1;
        $json = new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return ['j' => 2];
            }
        };
        $text = new class implements \Stringable {
            public function __toString(): string
            {
                return 'str';
            }
        };
        $resource = fopen('php://memory', 'r');
        $line = (new LineLogFormatter())->format($this->record([
            'nan' => NAN, 'inf' => INF, 'ninf' => -INF, 'float' => 1.0, 'null' => null, 'url' => 'a/b', 'é' => 'ü',
            'when' => new DateTimeImmutable('2001-01-01T00:00:00+00:00'), 'object' => $object, 'json' => $json, 'text' => $text,
            'resource' => $resource, 'list' => [1, [2]],
        ]));

        self::assertSame(
            '[2001-01-01T00:00:00.000+00:00] test.INFO: hi {"nan":"NaN","inf":"INF","ninf":"-INF","float":1.0,"null":null,"url":"a/b","é":"ü",'
            . '"when":"2001-01-01T00:00:00.000+00:00","object":{"stdClass":{"a":1}},"json":{' . json_encode($json::class, JSON_UNESCAPED_SLASHES) . ':{"j":2}},"text":{' . json_encode($text::class, JSON_UNESCAPED_SLASHES) . ':"str"},'
            . '"resource":"[resource(stream)]","list":[1,[2]]}' . "\n",
            $line,
        );
    }

    public function testTheFormatterStopsAtTenLevelsAndWritesExtraAfterTheContext(): void
    {
        $deep = 'bottom';
        for ($i = 0; $i < 12; $i++) {
            $deep = [$deep];
        }
        $record = new LogRecord(new DateTimeImmutable('2001-01-01T00:00:00+00:00'), 'test', LogLevel::Info, "two\r\nlines", ['d' => $deep], ['e' => 1]);
        $line = (new LineLogFormatter())->format($record);

        self::assertStringContainsString('"Over 9 levels deep, aborting normalization"', $line);
        self::assertStringNotContainsString('bottom', $line);
        self::assertStringStartsWith('[2001-01-01T00:00:00.000+00:00] test.INFO: two lines {"d":', $line);
        self::assertStringEndsWith('} {"e":1}' . "\n", $line);
        self::assertSame(
            str_repeat('[', 9) . '"Over 9 levels deep, aborting normalization"' . str_repeat(']', 9),
            substr($line, (int) strpos($line, '"d":') + 4, 9 + 44 + 9),
        );
    }

    public function testTheFormatterSubstitutesInvalidUtf8(): void
    {
        $line = (new LineLogFormatter())->format($this->record(['bad' => "a\xFFb"]));

        self::assertStringContainsString('"bad":"a' . "\u{FFFD}" . 'b"', $line);
    }

    public function testSeverityOrdersTheLevels(): void
    {
        self::assertTrue(LogLevel::Error->isAtLeast(LogLevel::Warning));
        self::assertTrue(LogLevel::Error->isAtLeast(LogLevel::Error));
        self::assertFalse(LogLevel::Warning->isAtLeast(LogLevel::Error));
        self::assertSame([600, 550, 500, 400, 300, 250, 200, 100], array_map(static fn(LogLevel $level): int => $level->severity(), LogLevel::cases()));
        self::assertSame('CRITICAL', LogLevel::Critical->name());
    }

    /** @param array<string, mixed> $context */
    private function record(array $context): LogRecord
    {
        return new LogRecord(new DateTimeImmutable('2001-01-01T00:00:00+00:00'), 'test', LogLevel::Info, 'hi', $context);
    }
}
