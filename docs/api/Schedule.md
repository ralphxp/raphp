# `Raphp\Schedule`

Generated from the code; do not edit by hand ([index](README.md)).

## Cron

`final readonly class Raphp\Schedule\Cron`

A cron expression (plan P11.9): when a scheduled task runs, to the minute, in a time zone.

```
┌ minute (0-59)
│ ┌ hour (0-23)
│ │ ┌ day of the month (1-31)
│ │ │ ┌ month (1-12, or jan-dec)
│ │ │ │ ┌ day of the week (0-7: sunday is 0 and 7, or sun-sat)
* * * * *
```

A field is `*`, a number, a range (`1-5`), a step (`*`/`15`, `0-30/10`, `5/20`: from 5 on) or a list of these
(`1,15,30`). `@hourly`, `@daily` (`@midnight`), `@weekly`, `@monthly` and `@yearly` (`@annually`) stand for the usual
five fields. As in every cron since Vixie's, when both day fields are restricted (neither starts with `*`), a day
matches either: `0 0 1 * mon` runs on the first of the month and on every Monday.

The time zone decides what "3 o'clock" is. Where the clocks go forward, a time that does not exist that night is
skipped; where they go back, a time in the hour that comes twice runs at its first occurrence only.

Properties:

- `readonly DateTimeZone $timezone`

### Cron::__construct()

```php
public function __construct(public string $expression, DateTimeZone|string $timezone = 'UTC')
```

- `@param` string $expression five fields, or a macro (`@daily`)
- `@param` DateTimeZone|string $timezone the zone the times are in; UTC by default
- `@throws` InvalidArgumentException when the expression is not valid, never matches, or the zone is not known

### Cron::next()

```php
public function next(DateTimeImmutable $after): DateTimeImmutable
```

The first time after `$after` (to the minute: a time in the same minute as `$after` is not after it) when the
expression matches, in the expression's time zone.

## Schedule

`final class Raphp\Schedule\Schedule`

The tasks an application runs on a schedule (plan P11.9), declared with
`\Raphp\Core\App\AppBuilder::withSchedule()` and run by the `Scheduler` in the master:

```php
->withSchedule(static function (Schedule $schedule, Database $db): void {
    $schedule->call('sessions.prune', '0,15,30,45 * * * *', static fn() => $db->execute('DELETE FROM sessions WHERE expires < now()'));
    $schedule->call('report.nightly', '30 2 * * *', static fn() => ..., timezone: 'Europe/Berlin');
})
```

A task runs in the master, in a fiber of its own: it must not block. Work that takes CPU belongs in a worker pool, or
on the job queue; the task only starts it.

### Schedule::call()

```php
public function call(
    string $name,
    string $cron,
    Closure $task,
    DateTimeZone|string $timezone = 'UTC',
    bool $overlap = false,
): Raphp\Schedule\Schedule
```

Runs `$task` whenever `$cron` matches.

- `@param` string $name how the task is named in the log and by `raphp schedule`
- `@param` string $cron five fields (`Cron`), or `@hourly`, `@daily`, `@weekly`, `@monthly`, `@yearly`
- `@param` Closure(): mixed $task
- `@param` DateTimeZone|string $timezone the zone the times are in
- `@param` bool $overlap whether a run starts while the one before is still running (by default it is skipped)
- `@throws` InvalidArgumentException when the name is empty or taken, or the expression or the zone is not valid

### Schedule::tasks()

```php
public function tasks(): array
```

- `@return` list<ScheduledTask> in the order they were added

## ScheduledTask

`final readonly class Raphp\Schedule\ScheduledTask`

A task of a `Schedule`: what runs, and when.

### ScheduledTask::__construct()

```php
public function __construct(
    public string $name,
    public Raphp\Schedule\Cron $cron,
    public Closure $task,
    public bool $overlap = false,
)
```

- `@param` Closure(): mixed $task
- `@param` bool $overlap whether a run starts while the one before is still running; by default it is skipped, with a warning

## Scheduler

`final class Raphp\Schedule\Scheduler`

Runs a `Schedule` in the master (plan P11.9): one timer wakes at the next time a task is due, and at least once
a second, and starts every task due by the wall clock, each in a fiber of its own.

- A task that fails is logged (error, with the exception) and runs again at its next time.
- A run that comes while the one before is still running is skipped, with a warning, unless the task allows overlap.
- Times missed while the machine slept, or the clock was set forward, are not caught up: the task runs once, late
  (with a warning when it is more than a second late), then at its next time.

Times are read from `$clock` (the wall clock), so the schedule follows the system's time, also when it is set; the
timer only waits.

Constants:

- `TICK = 1.0`: The longest the scheduler sleeps, in seconds: how soon it sees that the wall clock was set.
- `LATE = 1.0`: How late a run may be before it is logged as late, in seconds.

### Scheduler::__construct()

```php
public function __construct(
    public readonly Raphp\Schedule\Schedule $schedule,
    private readonly Psr\Log\LoggerInterface $logger,
    private readonly Psr\Clock\ClockInterface $clock = new \Raphp\Core\Clock\SystemClock(),
)
```

### Scheduler::start()

```php
public function start(): void
```

Starts the timer. It does not keep the event loop running by itself.

### Scheduler::stop()

```php
public function stop(): void
```

Stops the timer; runs under way go on to their end.

### Scheduler::nextRuns()

```php
public function nextRuns(): array
```

When each task runs next, by name; empty when stopped.

- `@return` array<string, DateTimeImmutable>

### Scheduler::upcoming()

```php
public function upcoming(): array
```

When each task would run next, from now, whether started or not.

- `@return` array<string, DateTimeImmutable>
