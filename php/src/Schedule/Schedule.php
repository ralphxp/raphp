<?php

declare(strict_types=1);

namespace Raphp\Schedule;

use Closure;
use DateTimeZone;
use InvalidArgumentException;

/**
 * The tasks an application runs on a schedule (plan P11.9), declared with
 * {@see \Raphp\Core\App\AppBuilder::withSchedule()} and run by the {@see Scheduler} in the master:
 *
 * ```php
 * ->withSchedule(static function (Schedule $schedule, Database $db): void {
 *     $schedule->call('sessions.prune', '0,15,30,45 * * * *', static fn() => $db->execute('DELETE FROM sessions WHERE expires < now()'));
 *     $schedule->call('report.nightly', '30 2 * * *', static fn() => ..., timezone: 'Europe/Berlin');
 * })
 * ```
 *
 * A task runs in the master, in a fiber of its own: it must not block. Work that takes CPU belongs in a worker pool, or
 * on the job queue; the task only starts it.
 */
final class Schedule
{
    /** @var array<string, ScheduledTask> */
    private array $tasks = [];

    /**
     * Runs `$task` whenever `$cron` matches.
     *
     * @param string $name how the task is named in the log and by `raphp schedule`
     * @param string $cron five fields ({@see Cron}), or `@hourly`, `@daily`, `@weekly`, `@monthly`, `@yearly`
     * @param Closure(): mixed $task
     * @param DateTimeZone|string $timezone the zone the times are in
     * @param bool $overlap whether a run starts while the one before is still running (by default it is skipped)
     *
     * @throws InvalidArgumentException when the name is empty or taken, or the expression or the zone is not valid
     */
    public function call(string $name, string $cron, Closure $task, DateTimeZone|string $timezone = 'UTC', bool $overlap = false): self
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('a scheduled task has a name');
        }
        if (isset($this->tasks[$name])) {
            throw new InvalidArgumentException("there is already a scheduled task named {$name}");
        }
        $this->tasks[$name] = new ScheduledTask($name, new Cron($cron, $timezone), $task, $overlap);

        return $this;
    }

    /** @return list<ScheduledTask> in the order they were added */
    public function tasks(): array
    {
        return array_values($this->tasks);
    }
}
