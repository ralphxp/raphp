# Scheduling

Tasks that run at set times, such as pruning old sessions every half hour or building a report each night, are
declared in `bootstrap/app.php` and run by the server itself. No system cron entry or extra process is needed.

```php
use Raphp\Database\Database;
use Raphp\Schedule\Schedule;

return App::configure(dirname(__DIR__))
    ->withRoutes('routes/web.php')
    ->withDatabase()
    ->withSchedule(static function (Schedule $schedule, Database $db): void {
        $schedule->call('sessions.prune', '0,30 * * * *', static fn() => $db->execute('DELETE FROM sessions WHERE expires < now()'));
        $schedule->call('report.nightly', '30 2 * * *', static fn() => ..., timezone: 'Europe/Berlin');
    })
    ->create();
```

The closure is given the `Schedule` first. Anything else it asks for by type comes from the container (the database,
your own services), as in a routes file.

## When: cron expressions

Five fields: minute, hour, day of the month, month, day of the week.

| Expression | Runs |
|---|---|
| `* * * * *` | every minute |
| `*/15 * * * *` | every quarter of an hour |
| `0 * * * *` | on the hour (also `@hourly`) |
| `30 2 * * *` | at 02:30 each day |
| `0 0 * * *` | at midnight (also `@daily`, `@midnight`) |
| `0 9 * * mon-fri` | at 09:00 on weekdays |
| `0 0 * * 0` | on Sundays (also `7`, `sun`, `@weekly`) |
| `0 0 1 * *` | on the first of each month (also `@monthly`) |
| `0 0 1 1 *` | on the first of January (also `@yearly`, `@annually`) |
| `5/20 * * * *` | at 5, 25 and 45 minutes past |

- A field is `*`, a number, a range (`1-5`), a step (`*/15`, `0-30/10`, or `5/20` for "from 5 on"), or a list of
  these (`1,15,30`).
- Months and days of the week may be names (`jan`, `mon`).
- **When both day fields are restricted, a day matches either**, as in every cron since Vixie's: `0 0 1 * mon` runs on
  the first of the month *and* on every Monday. If either field starts with `*`, both must match.
- **An expression that is not valid stops the start**, and so does one that can never run (`0 0 30 2 *`). Each says
  what is wrong.

## Time zones

Times are in UTC unless the task names a zone: `timezone: 'Europe/Berlin'`. On the night the clocks go forward, a
time that does not exist that night (02:30 in Berlin in March) is skipped. On the night they go back, a time in the
hour that comes twice runs once, at its first occurrence.

## How tasks run

- **In the master, in a fiber of their own.** A task must not block: a query through `Database`, a call to a worker
  pool, or an HTTP request is fine, since they wait without holding the server. Work that takes CPU belongs in a
  [worker pool](workers.md); the task only starts it. A task may return a `Future`, and the run lasts until it is done.
- **On time.** The scheduler wakes when the next task is due, and at least once a second, so a task starts within a
  second of its minute, usually within a few milliseconds. Times follow the wall clock, also when it is set.
- **A failure is logged and the schedule goes on.** The exception is logged as an error with the task's name, and the
  task runs again at its next time:

  ```
  master.ERROR: scheduled task report.nightly failed: connection refused {"task":"report.nightly","exception":"..."}
  ```

- **No overlap.** If a run is still going when the next time comes, that time is skipped, with a warning. Pass
  `overlap: true` to start the next run anyway.
- **No catching up.** Times missed while the machine slept or the server was down are not run afterwards. After a
  sleep, the task runs once, late (with a warning), then at its next time.
- **Once per server.** Each copy of the application you start runs the schedule. Run it on one machine, or have the
  task take a lock (a database row, for example) when it must run only once across machines.

## Seeing the schedule

```
$ vendor/bin/raphp schedule
TASK            WHEN          TIME ZONE      NEXT
sessions.prune  0,30 * * * *  UTC            2026-12-06 11:00 +00:00
report.nightly  30 2 * * *    Europe/Berlin  2026-12-07 02:30 +01:00
```

`--json` gives the same as a list.

## Testing

`Raphp\Schedule\Scheduler` reads the time from a PSR-20 clock. A `Psr\Clock\ClockInterface` in your services
(`withServices([ClockInterface::class => $clock])`) replaces the system clock. A clock set a moment before a minute
boundary shows a task running without waiting for the minute; `php/tests/Core/App/AppScheduleTest.php` does that.

## See also

- [`Schedule`](../api/Schedule.md#schedule), [`Cron`](../api/Schedule.md#cron) and
  [`Scheduler`](../api/Schedule.md#scheduler) in the API reference.
