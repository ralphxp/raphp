<?php

declare(strict_types=1);

namespace Raphp\Tests\Schedule;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Raphp\Schedule\Cron;

/** Cron expressions (plan P11.9): the fields, the macros, the next time, time zones and the nights the clocks change. */
final class CronTest extends TestCase
{
    /** @return iterable<string, array{string, string, list<string>}> expression, after (UTC), the next times (UTC) */
    public static function times(): iterable
    {
        yield 'every minute' => ['* * * * *', '2026-12-06 10:15:30', ['2026-12-06 10:16', '2026-12-06 10:17']];
        yield 'the same minute is not after' => ['* * * * *', '2026-12-06 10:15:00', ['2026-12-06 10:16']];
        yield 'across an hour' => ['* * * * *', '2026-12-06 10:59:59', ['2026-12-06 11:00']];
        yield 'across a year' => ['* * * * *', '2026-12-31 23:59:10', ['2027-01-01 00:00']];
        yield 'a step' => ['*/15 * * * *', '2026-12-06 10:16:00', ['2026-12-06 10:30', '2026-12-06 10:45', '2026-12-06 11:00']];
        yield 'a step from a value' => ['5/20 * * * *', '2026-12-06 10:00:00', ['2026-12-06 10:05', '2026-12-06 10:25', '2026-12-06 10:45', '2026-12-06 11:05']];
        yield 'a range with a step' => ['0 8-17/4 * * *', '2026-12-06 09:00:00', ['2026-12-06 12:00', '2026-12-06 16:00', '2026-12-07 08:00']];
        yield 'a list' => ['0,30 9,17 * * *', '2026-12-06 09:10:00', ['2026-12-06 09:30', '2026-12-06 17:00', '2026-12-06 17:30', '2026-12-07 09:00']];
        yield 'a day of the month' => ['0 0 31 * *', '2026-12-31 00:00:00', ['2027-01-31 00:00', '2027-03-31 00:00']];
        yield 'February the 29th' => ['0 12 29 2 *', '2026-01-01 00:00:00', ['2028-02-29 12:00', '2032-02-29 12:00']];
        yield 'a weekday by name' => ['0 9 * * mon-fri', '2026-12-04 10:00:00', ['2026-12-07 09:00', '2026-12-08 09:00']]; // a Friday, then Monday
        yield 'sunday is 0 and 7' => ['0 9 * * 7', '2026-12-04 00:00:00', ['2026-12-06 09:00', '2026-12-13 09:00']];
        yield 'months by name' => ['0 0 1 jan,JUL *', '2026-12-06 00:00:00', ['2027-01-01 00:00', '2027-07-01 00:00']];
        yield 'both day fields: either' => ['0 0 13 * fri', '2026-11-01 00:00:00', ['2026-11-06 00:00', '2026-11-13 00:00', '2026-11-20 00:00', '2026-11-27 00:00', '2026-12-04 00:00']];
        yield 'one day field a step from *: both' => ['0 0 13 * */5', '2026-01-01 00:00:00', ['2026-02-13 00:00', '2026-03-13 00:00', '2026-09-13 00:00']]; // a 13th that is a Sunday or a Friday (0 and 5)
        yield '@hourly' => ['@hourly', '2026-12-06 10:15:00', ['2026-12-06 11:00']];
        yield '@daily' => ['@daily', '2026-12-06 10:15:00', ['2026-12-07 00:00']];
        yield '@midnight' => ['@MIDNIGHT', '2026-12-06 10:15:00', ['2026-12-07 00:00']];
        yield '@weekly: sundays' => ['@weekly', '2026-12-06 10:15:00', ['2026-12-13 00:00']];
        yield '@monthly' => ['@monthly', '2026-12-06 10:15:00', ['2027-01-01 00:00']];
        yield '@yearly' => ['@yearly', '2026-12-06 10:15:00', ['2027-01-01 00:00', '2028-01-01 00:00']];
        yield '@annually' => ['@annually', '2026-12-06 10:15:00', ['2027-01-01 00:00']];
        yield 'spaces' => ["  0\t12   * * *  ", '2026-12-06 10:15:00', ['2026-12-06 12:00']];
    }

    /** @param list<string> $expected */
    #[DataProvider('times')]
    public function testNext(string $expression, string $after, array $expected): void
    {
        $cron = new Cron($expression);
        $time = new DateTimeImmutable("{$after} UTC");
        foreach ($expected as $next) {
            $time = $cron->next($time);
            self::assertSame($next, $time->format('Y-m-d H:i'));
            self::assertSame('UTC', $time->getTimezone()->getName());
        }
    }

    public function testATimeZone(): void
    {
        $cron = new Cron('0 3 * * *', 'Asia/Kolkata'); // UTC+5:30

        $next = $cron->next(new DateTimeImmutable('2026-12-06 00:00:00 UTC'));

        self::assertSame('2026-12-07 03:00 +05:30', $next->format('Y-m-d H:i P'));
        self::assertSame('2026-12-06 21:30', $next->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i'));
        self::assertSame('Asia/Kolkata', $cron->timezone->getName());
    }

    public function testWhereTheClocksGoForwardATimeThatDoesNotExistIsSkipped(): void
    {
        // Berlin, 2026-03-29: 02:00 becomes 03:00
        $cron = new Cron('30 2 * * *', new DateTimeZone('Europe/Berlin'));

        self::assertSame('2026-03-30 02:30 +02:00', $cron->next(new DateTimeImmutable('2026-03-28 12:00 UTC'))->format('Y-m-d H:i P'));
        self::assertSame('2026-03-28 02:30 +01:00', $cron->next(new DateTimeImmutable('2026-03-27 12:00 UTC'))->format('Y-m-d H:i P'));

        $hourly = new Cron('0 * * * *', 'Europe/Berlin');
        $after = $hourly->next(new DateTimeImmutable('2026-03-29 00:30 UTC')); // 01:30 in Berlin
        self::assertSame('2026-03-29 03:00 +02:00', $after->format('Y-m-d H:i P'), 'one hour later in UTC');
    }

    public function testWhereTheClocksGoBackATimeInTheRepeatedHourRunsOnce(): void
    {
        // Berlin, 2026-10-25: 03:00 becomes 02:00, so 02:00 to 02:59 come twice
        $cron = new Cron('30 2 * * *', 'Europe/Berlin');
        $first = $cron->next(new DateTimeImmutable('2026-10-24 12:00 UTC'));
        self::assertSame('2026-10-25 02:30 +02:00', $first->format('Y-m-d H:i P'));
        self::assertSame('2026-10-26 02:30 +01:00', $cron->next($first)->format('Y-m-d H:i P'), 'not again at 02:30 +01:00');

        $quarter = new Cron('*/30 * * * *', 'Europe/Berlin');
        $times = [];
        $time = new DateTimeImmutable('2026-10-25 00:00 UTC'); // 02:00 +02:00
        for ($i = 0; $i < 4; $i++) {
            $time = $quarter->next($time);
            $times[] = $time->format('H:i P');
        }
        self::assertSame(['02:30 +02:00', '03:00 +01:00', '03:30 +01:00', '04:00 +01:00'], $times, 'the second 02:00 and 02:30 are skipped');
    }

    public function testFromInsideTheRepeatedHour(): void
    {
        // Berlin, 2026-10-25, 01:15 UTC: 02:15 for the second time (+01:00); 02:30 +02:00 came already
        $cron = new Cron('30 2 * * *', 'Europe/Berlin');
        self::assertSame('2026-10-26 02:30 +01:00', $cron->next(new DateTimeImmutable('2026-10-25 01:15 UTC'))->format('Y-m-d H:i P'));

        // Lord Howe Island, 2026-04-05: 02:00 +11:00 becomes 01:30 +10:30, half an hour back
        $howe = new Cron('45 1 * * *', 'Australia/Lord_Howe');
        self::assertSame('2026-04-05 01:45 +11:00', $howe->next(new DateTimeImmutable('2026-04-04 14:00 UTC'))->format('Y-m-d H:i P'));
        self::assertSame('2026-04-06 01:45 +10:30', $howe->next(new DateTimeImmutable('2026-04-04 15:05 UTC'))->format('Y-m-d H:i P'), 'from 01:35 the second time');
    }

    /** @return iterable<string, array{string, string}> */
    public static function mistakes(): iterable
    {
        yield 'four fields' => ['* * * *', 'five fields'];
        yield 'six fields' => ['* * * * * *', 'five fields'];
        yield 'empty' => ['', 'five fields'];
        yield 'an unknown macro' => ['@reboot', 'five fields'];
        yield 'a minute too big' => ['60 * * * *', '"60" is not a minute (0 to 59)'];
        yield 'an hour too big' => ['0 24 * * *', '"24" is not a hour (0 to 23)'];
        yield 'day 0' => ['0 0 0 * *', '"0" is not a day of the month (1 to 31)'];
        yield 'day 32' => ['0 0 32 * *', '"32" is not a day of the month'];
        yield 'month 13' => ['0 0 1 13 *', '"13" is not a month (1 to 12, or a name)'];
        yield 'month 0' => ['0 0 1 0 *', '"0" is not a month'];
        yield 'weekday 8' => ['0 0 * * 8', '"8" is not a day of the week (0 to 7, or a name)'];
        yield 'a name where there are none' => ['mon * * * *', '"mon" is not a minute'];
        yield 'a month name for a weekday' => ['0 0 * * jan', '"jan" is not a day of the week'];
        yield 'backwards' => ['0 0 * * 5-4', 'the day of the week range 5-4 goes backwards'];
        yield 'step 0' => ['*/0 * * * *', 'a minute step is 1 to 59, not 0'];
        yield 'a step too big' => ['0 */24 * * *', 'a hour step is 1 to 23, not 24'];
        yield 'not a number' => ['1.5 * * * *', '"1.5" is not a minute (a number'];
        yield 'an empty list item' => ['1,,2 * * * *', '"" is not a minute'];
        yield 'a negative number' => ['-1 * * * *', '"-1" is not a minute'];
        yield 'never: 30 February' => ['0 0 30 2 *', 'never matches'];
        yield 'never: 31 in short months' => ['0 0 31 4,6,9,11 *', 'never matches'];
    }

    #[DataProvider('mistakes')]
    public function testMistakes(string $expression, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote($message, '/') . '/');
        new Cron($expression);
    }

    public function testWhatIsNotAMistake(): void
    {
        self::assertSame('2027-02-28 00:00', (new Cron('0 0 30,28 2 *'))->next(new DateTimeImmutable('2026-12-06 UTC'))->format('Y-m-d H:i'), 'one day of the list is enough');
        self::assertSame('2027-02-01 00:00', (new Cron('0 0 30 2 mon'))->next(new DateTimeImmutable('2026-12-06 UTC'))->format('Y-m-d H:i'), 'with a weekday too, either matches: Mondays in February');
        self::assertSame('0 0 30 2 mon', (new Cron('0 0 30 2 mon'))->expression);
    }

    public function testAnUnknownTimeZone(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/"Mars\/Olympus" is not a time zone/');
        new Cron('* * * * *', 'Mars/Olympus');
    }
}
