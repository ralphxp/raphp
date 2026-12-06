<?php

declare(strict_types=1);

namespace Raphp\Schedule;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * A cron expression (plan P11.9): when a scheduled task runs, to the minute, in a time zone.
 *
 * ```
 * ┌ minute (0-59)
 * │ ┌ hour (0-23)
 * │ │ ┌ day of the month (1-31)
 * │ │ │ ┌ month (1-12, or jan-dec)
 * │ │ │ │ ┌ day of the week (0-7: sunday is 0 and 7, or sun-sat)
 * * * * * *
 * ```
 *
 * A field is `*`, a number, a range (`1-5`), a step (`*`/`15`, `0-30/10`, `5/20`: from 5 on) or a list of these
 * (`1,15,30`). `@hourly`, `@daily` (`@midnight`), `@weekly`, `@monthly` and `@yearly` (`@annually`) stand for the usual
 * five fields. As in every cron since Vixie's, when both day fields are restricted (neither starts with `*`), a day
 * matches either: `0 0 1 * mon` runs on the first of the month and on every Monday.
 *
 * The time zone decides what "3 o'clock" is. Where the clocks go forward, a time that does not exist that night is
 * skipped; where they go back, a time in the hour that comes twice runs at its first occurrence only.
 */
final readonly class Cron
{
    private const array MACROS = [
        '@yearly' => '0 0 1 1 *',
        '@annually' => '0 0 1 1 *',
        '@monthly' => '0 0 1 * *',
        '@weekly' => '0 0 * * 0',
        '@daily' => '0 0 * * *',
        '@midnight' => '0 0 * * *',
        '@hourly' => '0 * * * *',
    ];

    private const array MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    private const array DAYS = ['sun' => 0, 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6];

    /** The longest month of each month: February has its 29th in leap years. */
    private const array MONTH_DAYS = [1 => 31, 2 => 29, 3 => 31, 4 => 30, 5 => 31, 6 => 30, 7 => 31, 8 => 31, 9 => 30, 10 => 31, 11 => 30, 12 => 31];

    public DateTimeZone $timezone;

    /** @var array<int, true> */
    private array $minutes;

    /** @var array<int, true> */
    private array $hours;

    /** @var array<int, true> */
    private array $days;

    /** @var array<int, true> */
    private array $months;

    /** @var array<int, true> */
    private array $weekdays;

    /** Whether a day must match both day fields (one of them starts with `*`), or either. */
    private bool $bothDays;

    /**
     * @param string $expression five fields, or a macro (`@daily`)
     * @param DateTimeZone|string $timezone the zone the times are in; UTC by default
     *
     * @throws InvalidArgumentException when the expression is not valid, never matches, or the zone is not known
     */
    public function __construct(public string $expression, DateTimeZone|string $timezone = 'UTC')
    {
        try {
            $this->timezone = $timezone instanceof DateTimeZone ? $timezone : new DateTimeZone($timezone);
        } catch (\Exception) {
            throw new InvalidArgumentException("\"{$timezone}\" is not a time zone (Europe/Berlin, UTC)");
        }
        $text = strtolower(trim($expression));
        $text = self::MACROS[$text] ?? $text;
        $fields = preg_split('/\s+/', $text);
        if ($fields === false || \count($fields) !== 5) {
            throw new InvalidArgumentException("\"{$expression}\" is not a cron expression: five fields (minute hour day month weekday), or @hourly, @daily, @weekly, @monthly, @yearly");
        }
        $this->minutes = self::field($fields[0], 0, 59, [], 'minute', $expression);
        $this->hours = self::field($fields[1], 0, 23, [], 'hour', $expression);
        $this->days = self::field($fields[2], 1, 31, [], 'day of the month', $expression);
        $this->months = self::field($fields[3], 1, 12, self::MONTHS, 'month', $expression);
        $weekdays = self::field($fields[4], 0, 7, self::DAYS, 'day of the week', $expression);
        if (isset($weekdays[7])) {
            $weekdays[0] = true; // 7 is Sunday too
        }
        $this->weekdays = $weekdays;
        $this->bothDays = str_starts_with($fields[2], '*') || str_starts_with($fields[4], '*');
        if ($this->bothDays && !self::possible($this->days, $this->months)) {
            throw new InvalidArgumentException("\"{$expression}\" never matches: none of its months has that day");
        }
    }

    /**
     * The first time after `$after` (to the minute: a time in the same minute as `$after` is not after it) when the
     * expression matches, in the expression's time zone.
     */
    public function next(DateTimeImmutable $after): DateTimeImmutable
    {
        $timestamp = intdiv($after->getTimestamp(), 60) * 60 + 60;
        while (true) {
            $time = (new DateTimeImmutable("@{$timestamp}"))->setTimezone($this->timezone);
            [$year, $month, $day, $hour, $minute, $weekday] = array_map(intval(...), explode(' ', $time->format('Y n j G i w')));
            if (!isset($this->months[$month])) {
                $next = $time->setDate($year, $month + 1, 1)->setTime(0, 0);
            } elseif (!$this->dayMatches($day, $weekday)) {
                $next = $time->setDate($year, $month, $day + 1)->setTime(0, 0);
            } elseif (!isset($this->hours[$hour])) {
                $next = $time->setTime($hour + 1, 0);
            } elseif (!isset($this->minutes[$minute])) {
                $next = $time->setTime($hour, $minute + 1);
            } elseif ($this->repeated($time)) {
                $next = $time->setTimestamp($timestamp + 60); // the second time this wall-clock minute comes, the night the clocks go back
            } else {
                return $time;
            }
            // never back: PHP (8.1 on) keeps the occurrence it is in when a wall-clock time comes twice; were it to take the
            // earlier one, the search would go round in circles
            $timestamp = max($next->getTimestamp(), $timestamp + 60);
        }
    }

    private function dayMatches(int $day, int $weekday): bool
    {
        $inMonth = isset($this->days[$day]);
        $inWeek = isset($this->weekdays[$weekday]);

        return $this->bothDays ? $inMonth && $inWeek : $inMonth || $inWeek;
    }

    /** Whether this wall-clock minute came already, before the clocks went back. */
    private function repeated(DateTimeImmutable $time): bool
    {
        $now = $time->getTimestamp();
        $drop = $time->setTimestamp($now - 3 * 3600)->getOffset() - $time->getOffset();

        return $drop > 0 && $time->setTimestamp($now - $drop)->format('Y-m-d H:i') === $time->format('Y-m-d H:i');
    }

    /**
     * @param array<string, int> $names
     *
     * @return array<int, true>
     *
     * @throws InvalidArgumentException
     */
    private static function field(string $field, int $min, int $max, array $names, string $what, string $expression): array
    {
        $values = [];
        foreach (explode(',', $field) as $item) {
            if (preg_match('/\A(?:(\*)|([a-z0-9]+)(?:-([a-z0-9]+))?)(?:\/([0-9]+))?\z/', $item, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
                throw new InvalidArgumentException("\"{$expression}\": \"{$item}\" is not a {$what} (a number, a range a-b, a step */n, or a list of these)");
            }
            [, $star, $first, $last, $every] = $match;
            if ($star !== null || $first === null) {
                [$from, $to] = [$min, $max];
            } else {
                $from = self::value($first, $min, $max, $names, $what, $expression);
                $to = $last !== null ? self::value($last, $min, $max, $names, $what, $expression) : ($every !== null ? $max : $from);
                if ($to < $from) {
                    throw new InvalidArgumentException("\"{$expression}\": the {$what} range {$first}-{$last} goes backwards");
                }
            }
            $step = $every === null ? 1 : (int) $every;
            if ($step < 1 || $step > $max) {
                throw new InvalidArgumentException("\"{$expression}\": a {$what} step is 1 to {$max}, not {$every}");
            }
            for ($value = $from; $value <= $to; $value += $step) {
                $values[$value] = true;
            }
        }

        return $values;
    }

    /**
     * @param array<string, int> $names
     *
     * @throws InvalidArgumentException
     */
    private static function value(string $text, int $min, int $max, array $names, string $what, string $expression): int
    {
        $value = $names[$text] ?? (ctype_digit($text) ? (int) $text : null);
        if ($value === null || $value < $min || $value > $max) {
            throw new InvalidArgumentException("\"{$expression}\": \"{$text}\" is not a {$what} ({$min} to {$max}" . ($names === [] ? '' : ', or a name') . ')');
        }

        return $value;
    }

    /**
     * @param array<int, true> $days
     * @param array<int, true> $months
     */
    private static function possible(array $days, array $months): bool
    {
        foreach (array_keys($months) as $month) {
            foreach (array_keys($days) as $day) {
                if ($day <= self::MONTH_DAYS[$month]) {
                    return true;
                }
            }
        }

        return false;
    }
}
