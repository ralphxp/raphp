<?php

declare(strict_types=1);

namespace Raphp\Schedule;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

use function Raphp\Async\async;

use Raphp\Async\Future;
use Raphp\Core\Clock\SystemClock;
use Revolt\EventLoop;
use Throwable;

/**
 * Runs a {@see Schedule} in the master (plan P11.9): one timer wakes at the next time a task is due, and at least once
 * a second, and starts every task due by the wall clock, each in a fiber of its own.
 *
 * - A task that fails is logged (error, with the exception) and runs again at its next time.
 * - A run that comes while the one before is still running is skipped, with a warning, unless the task allows overlap.
 * - Times missed while the machine slept, or the clock was set forward, are not caught up: the task runs once, late
 *   (with a warning when it is more than a second late), then at its next time.
 *
 * Times are read from `$clock` (the wall clock), so the schedule follows the system's time, also when it is set; the
 * timer only waits.
 */
final class Scheduler
{
    /** The longest the scheduler sleeps, in seconds: how soon it sees that the wall clock was set. */
    public const float TICK = 1.0;

    /** How late a run may be before it is logged as late, in seconds. */
    public const float LATE = 1.0;

    private ?string $timer = null;

    /** @var array<string, true> the tasks running now */
    private array $running = [];

    /** @var array<string, DateTimeImmutable> when each task runs next */
    private array $due = [];

    public function __construct(
        public readonly Schedule $schedule,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock = new SystemClock(),
    ) {}

    /** Starts the timer. It does not keep the event loop running by itself. */
    public function start(): void
    {
        if ($this->timer !== null) {
            return;
        }
        $this->due = $this->upcoming();
        $this->sleep();
    }

    /** Stops the timer; runs under way go on to their end. */
    public function stop(): void
    {
        if ($this->timer !== null) {
            EventLoop::cancel($this->timer);
            $this->timer = null;
        }
        $this->due = [];
    }

    /**
     * When each task runs next, by name; empty when stopped.
     *
     * @return array<string, DateTimeImmutable>
     */
    public function nextRuns(): array
    {
        return $this->due;
    }

    /**
     * When each task would run next, from now, whether started or not.
     *
     * @return array<string, DateTimeImmutable>
     */
    public function upcoming(): array
    {
        $now = $this->clock->now();
        $next = [];
        foreach ($this->schedule->tasks() as $task) {
            $next[$task->name] = $task->cron->next($now);
        }

        return $next;
    }

    private function sleep(): void
    {
        if ($this->due === []) {
            return;
        }
        $first = min(array_map(self::seconds(...), $this->due));
        $wait = min(self::TICK, max(0.0, $first - self::seconds($this->clock->now())));
        $this->timer = EventLoop::unreference(EventLoop::delay($wait, $this->tick(...)));
    }

    private function tick(): void
    {
        $now = $this->clock->now();
        foreach ($this->schedule->tasks() as $task) {
            $due = $this->due[$task->name];
            if (self::seconds($due) <= self::seconds($now)) {
                $this->due[$task->name] = $task->cron->next($now);
                $this->run($task, self::seconds($now) - self::seconds($due), $due);
            }
        }
        $this->sleep();
    }

    private function run(ScheduledTask $task, float $late, DateTimeImmutable $due): void
    {
        if ($late > self::LATE) {
            $this->logger->warning("scheduled task {$task->name} runs " . round($late, 1) . ' s late', ['task' => $task->name, 'late' => round($late, 1), 'due' => $due->format(DATE_ATOM)]);
        }
        if (isset($this->running[$task->name]) && !$task->overlap) {
            $this->logger->warning("scheduled task {$task->name} skipped: the run before is still running", ['task' => $task->name]);

            return;
        }
        $this->running[$task->name] = true;
        async(function () use ($task): void {
            $started = hrtime(true);
            try {
                $result = ($task->task)();
                if ($result instanceof Future) {
                    $result->await();
                }
                $ms = round((hrtime(true) - $started) / 1e6, 1);
                $this->logger->debug("scheduled task {$task->name} done in {$ms} ms", ['task' => $task->name, 'ms' => $ms]);
            } catch (Throwable $e) {
                $this->logger->error("scheduled task {$task->name} failed: {$e->getMessage()}", ['task' => $task->name, 'exception' => $e]);
            } finally {
                unset($this->running[$task->name]);
            }
        });
    }

    private static function seconds(DateTimeImmutable $time): float
    {
        return (float) $time->format('U.u');
    }
}
