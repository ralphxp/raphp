<?php

declare(strict_types=1);

namespace Raphp\Tests\Schedule;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;

use function Raphp\Async\async;

use Raphp\Async\DeferredFuture;

use function Raphp\Async\delay;

use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\LogLevel;
use Raphp\Core\Logging\LogRecord;
use Raphp\Core\Logging\MemoryHandler;
use Raphp\Schedule\Schedule;
use Raphp\Schedule\Scheduler;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\Recorder;
use Raphp\Tests\Support\ShiftedClock;
use RuntimeException;

/**
 * The scheduler (plan P11.9) on the real event loop, with the wall clock moved to a moment before a minute boundary:
 * on time, failures logged, no overlap, no catching up.
 */
final class SchedulerTest extends AsyncTestCase
{
    private MemoryHandler $logs;

    private ShiftedClock $clock;

    private ?Scheduler $scheduler = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logs = new MemoryHandler();
        $this->clock = new ShiftedClock();
    }

    protected function tearDown(): void
    {
        $this->scheduler?->stop();
        parent::tearDown();
    }

    public function testATaskRunsOnTimeAcrossAMinuteBoundary(): void
    {
        $ran = [];
        $schedule = (new Schedule())->call('tick', '* * * * *', function () use (&$ran): void {
            $ran[] = $this->clock->seconds();
        });
        $boundary = $this->clock->beforeMinute(0.4);
        $this->start($schedule);
        self::assertSame($boundary, $this->scheduler?->nextRuns()['tick']->getTimestamp());

        $this->waitFor(static function () use (&$ran): bool {
            return $ran !== [];
        });

        self::assertCount(1, $ran);
        self::assertGreaterThanOrEqual($boundary, $ran[0], 'not before its time');
        self::assertLessThan($boundary + Scheduler::TICK, $ran[0], 'within a tick');
        self::assertSame($boundary + 60, $this->scheduler?->nextRuns()['tick']->getTimestamp(), 'then the next minute');
        self::assertFalse($this->logs->hasWarningRecords());
        self::assertTrue($this->logs->hasRecordThatContains('scheduled task tick done in ', LogLevel::Debug));
    }

    #[Group('timing')]
    public function testOnTimeToATenthOfASecond(): void
    {
        $ran = [];
        $schedule = (new Schedule())->call('tick', '* * * * *', function () use (&$ran): void {
            $ran[] = $this->clock->seconds();
        });
        $boundary = $this->clock->beforeMinute(0.4);
        $this->start($schedule);
        $this->waitFor(static function () use (&$ran): bool {
            return $ran !== [];
        });

        self::assertEqualsWithDelta($boundary + 0.05, $ran[0], 0.05, 'from the minute to 0.1 s after it');
    }

    public function testAFailingTaskIsLoggedAndRunsAgainAtItsNextTime(): void
    {
        $runs = 0;
        $schedule = (new Schedule())->call('report', '* * * * *', static function () use (&$runs): void {
            $runs++;

            throw new RuntimeException("run {$runs} failed");
        });
        $this->clock->beforeMinute(0.3);
        $this->start($schedule);
        $this->waitFor(fn(): bool => $this->errors() === 1);
        $this->clock->beforeMinute(0.3);
        $this->waitFor(fn(): bool => $this->errors() === 2);

        self::assertSame(2, $runs);
        $errors = array_values(array_filter($this->logs->getRecords(), static fn(LogRecord $record): bool => $record->level === LogLevel::Error));
        self::assertSame('scheduled task report failed: run 1 failed', $errors[0]->message);
        self::assertSame('report', $errors[0]->context['task']);
        self::assertInstanceOf(RuntimeException::class, $errors[0]->context['exception']);
        self::assertSame('scheduled task report failed: run 2 failed', $errors[1]->message);
    }

    public function testAFailedFutureIsAFailure(): void
    {
        $schedule = (new Schedule())->call('later', '* * * * *', static fn() => async(static function (): never {
            delay(0.01);

            throw new RuntimeException('late failure');
        }));
        $this->clock->beforeMinute(0.2);
        $this->start($schedule);
        $this->waitFor(fn(): bool => $this->errors() === 1);

        self::assertTrue($this->logs->hasErrorThatPasses(static fn(LogRecord $record): bool => $record->message === 'scheduled task later failed: late failure'));
    }

    public function testARunIsSkippedWhileTheOneBeforeIsStillRunning(): void
    {
        $runs = new Recorder();
        $release = new DeferredFuture();
        $schedule = (new Schedule())->call('slow', '* * * * *', static function () use ($runs, $release): void {
            $runs->add();
            $release->getFuture()->await();
        });
        $this->clock->beforeMinute(0.2);
        $this->start($schedule);
        $this->waitFor(static fn(): bool => $runs->count() === 1);

        $this->clock->beforeMinute(0.2);
        $this->waitFor(fn(): bool => $this->logs->hasWarningRecords());
        self::assertSame(1, $runs->count(), 'skipped');
        self::assertTrue($this->logs->hasWarningThatPasses(static fn(LogRecord $record): bool => $record->message === 'scheduled task slow skipped: the run before is still running' && $record->context['task'] === 'slow'));

        $release->complete();
        delay(0.01);
        $this->clock->beforeMinute(0.2);
        $this->waitFor(static fn(): bool => $runs->count() === 2); // once it has ended, the next time runs
    }

    public function testOverlapWhenAllowed(): void
    {
        $runs = 0;
        $release = new DeferredFuture();
        $schedule = (new Schedule())->call('slow', '* * * * *', static function () use (&$runs, $release): void {
            $runs++;
            $release->getFuture()->await();
        }, overlap: true);
        $this->clock->beforeMinute(0.2);
        $this->start($schedule);
        $this->waitFor(static function () use (&$runs): bool {
            return $runs === 1;
        });
        $this->clock->beforeMinute(0.2);
        $this->waitFor(static function () use (&$runs): bool {
            return $runs === 2;
        });

        self::assertFalse($this->logs->hasWarningRecords());
        $release->complete();
    }

    public function testMissedTimesAreNotCaughtUp(): void
    {
        $runs = 0;
        $schedule = (new Schedule())->call('tick', '* * * * *', static function () use (&$runs): void {
            $runs++;
        });
        $this->clock->beforeMinute(30.0);
        $this->start($schedule);
        $first = $this->scheduler?->nextRuns()['tick']->getTimestamp();

        for ($minute = 0; $minute < 4; $minute++) {
            $this->clock->beforeMinute(0.0); // minute after minute ...
        }
        $boundary = $this->clock->beforeMinute(55.0); // ... to 5 s past the fourth: as after a sleep
        $this->waitFor(static function () use (&$runs): bool {
            return $runs === 1;
        });
        delay(0.2);

        self::assertSame(1, $runs, 'once, not for every minute missed');
        self::assertTrue($this->logs->hasWarningThatPasses(static fn(LogRecord $record): bool => preg_match('/\\Ascheduled task tick runs \\d+(\\.\\d)? s late\\z/', $record->message) === 1 && $record->context['late'] > 180));
        self::assertSame($boundary, $this->scheduler?->nextRuns()['tick']->getTimestamp(), 'then at the next time from now');
        self::assertGreaterThan($first, $boundary);
    }

    public function testStop(): void
    {
        $runs = 0;
        $schedule = (new Schedule())->call('tick', '* * * * *', static function () use (&$runs): void {
            $runs++;
        });
        $this->clock->beforeMinute(0.2);
        $this->start($schedule);
        $this->scheduler?->start(); // twice is once
        $this->scheduler?->stop();
        self::assertSame([], $this->scheduler?->nextRuns());
        delay(0.4);

        self::assertSame(0, $runs);
    }

    public function testTheTasksOfASchedule(): void
    {
        $schedule = (new Schedule())
            ->call('b', '@daily', static fn() => null)
            ->call('a', '0 3 * * *', static fn() => null, timezone: 'Europe/Berlin', overlap: true);

        $tasks = $schedule->tasks();
        self::assertSame(['b', 'a'], array_map(static fn($task): string => $task->name, $tasks));
        self::assertSame('Europe/Berlin', $tasks[1]->cron->timezone->getName());
        self::assertTrue($tasks[1]->overlap);
        self::assertFalse($tasks[0]->overlap);

        try {
            $schedule->call('a', '@hourly', static fn() => null);
            self::fail('a name twice');
        } catch (InvalidArgumentException $e) {
            self::assertSame('there is already a scheduled task named a', $e->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/a scheduled task has a name/');
        $schedule->call(' ', '@hourly', static fn() => null);
    }

    public function testAnEmptyScheduleArmsNothing(): void
    {
        $this->start(new Schedule());
        self::assertSame([], $this->scheduler?->nextRuns());
    }

    private function start(Schedule $schedule): void
    {
        $this->scheduler = new Scheduler($schedule, new Logger('test', [$this->logs]), $this->clock);
        $this->scheduler->start();
    }

    /** @param \Closure(): bool $done */
    private function waitFor(\Closure $done, float $seconds = 3.0): void
    {
        $until = microtime(true) + $seconds;
        while (!$done()) {
            if (microtime(true) > $until) {
                self::fail('waited too long');
            }
            delay(0.01);
        }
    }

    private function errors(): int
    {
        return \count(array_filter($this->logs->getRecords(), static fn(LogRecord $record): bool => $record->level === LogLevel::Error));
    }
}
