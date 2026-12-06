<?php

declare(strict_types=1);

namespace Raphp\Tests\Core\App;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Raphp\Core\App\NewProject;
use Raphp\Tests\Support\ChildProcess;

/**
 * The done-when of plan P11.9 for the scheduler: an application made from the template, with `->withSchedule()`, runs
 * its task on time across a minute boundary, and logs the one that fails; `raphp schedule` lists them. Run as
 * `bin/raphp`, with a wall clock put 1.5 s before a minute boundary.
 */
#[Group('slow')]
final class AppScheduleTest extends TestCase
{
    private const string RAPHP = __DIR__ . '/../../../../bin/raphp';

    private string $folder = '';

    protected function tearDown(): void
    {
        if ($this->folder !== '' && is_dir($this->folder)) {
            exec('rm -rf ' . escapeshellarg($this->folder));
        }
    }

    public function testAScheduledTaskRunsOnTimeAcrossAMinuteBoundary(): void
    {
        $this->makeApp();

        $result = (new ChildProcess())->run(self::RAPHP, ['schedule-check', "--app={$this->folder}"], timeout: 30.0, readyMarker: '');

        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        $report = json_decode(trim($result->stdout), true);
        self::assertIsArray($report, $result->stdout);
        self::assertIsInt($report['boundary']);
        self::assertIsArray($report['ran']);
        self::assertCount(1, $report['ran'], 'once');
        self::assertGreaterThanOrEqual($report['boundary'], $report['ran'][0], 'not before the minute');
        self::assertLessThan($report['boundary'] + 1.0, $report['ran'][0], 'within the scheduler\'s tick of it');
        self::assertStringContainsString('scheduled task broken failed: broken on purpose', $result->stderr, 'the failure is logged');
        self::assertStringContainsString('RuntimeException', $result->stderr, 'with the exception');
    }

    public function testRaphpScheduleListsTheTasks(): void
    {
        $this->makeApp();

        $result = (new ChildProcess())->run(self::RAPHP, ['schedule', "--app={$this->folder}"], timeout: 30.0, readyMarker: '');

        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertMatchesRegularExpression(
            '/\ATASK +WHEN +TIME ZONE +NEXT\nstamp +\* \* \* \* \* +UTC +\d{4}-\d\d-\d\d \d\d:\d\d \+00:00\nbroken +\* \* \* \* \* +UTC +.+\nnightly +30 2 \* \* \* +Asia\/Kolkata +\d{4}-\d\d-\d\d 02:30 \+05:30\n\z/',
            $result->stdout,
        );

        $json = (new ChildProcess())->run(self::RAPHP, ['schedule', '--json', "--app={$this->folder}"], timeout: 30.0, readyMarker: '');
        $tasks = json_decode($json->stdout, true);
        self::assertIsArray($tasks);
        self::assertSame(['stamp', 'broken', 'nightly'], array_column($tasks, 'name'));
        self::assertIsArray($tasks[2]);
        self::assertSame('30 2 * * *', $tasks[2]['cron']);
    }

    public function testWithoutASchedule(): void
    {
        $this->folder = sys_get_temp_dir() . '/raphp-schedule-app-' . bin2hex(random_bytes(4));
        (new NewProject())->create('web', $this->folder);

        $result = (new ChildProcess())->run(self::RAPHP, ['schedule', "--app={$this->folder}"], timeout: 30.0, readyMarker: '');

        self::assertSame(1, $result->exitCode);
        self::assertSame("raphp schedule: the application has no schedule: call ->withSchedule(...) in bootstrap/app.php\n", $result->stderr);
    }

    private function makeApp(): void
    {
        $this->folder = sys_get_temp_dir() . '/raphp-schedule-app-' . bin2hex(random_bytes(4));
        (new NewProject())->create('web', $this->folder);
        $bootstrap = (string) file_get_contents("{$this->folder}/bootstrap/app.php");
        $bootstrap = str_replace('    ->create();', <<<'PHP'
                ->withServices([Psr\Clock\ClockInterface::class => new \App\NearMinuteClock(1.5)])
                ->withSchedule(static function (Raphp\Schedule\Schedule $schedule, Psr\Clock\ClockInterface $clock): void {
                    $schedule->call('stamp', '* * * * *', static fn() => \App\ScheduleCheck::stamp($clock));
                    $schedule->call('broken', '* * * * *', static fn() => throw new RuntimeException('broken on purpose'));
                    $schedule->call('nightly', '30 2 * * *', static fn() => null, timezone: 'Asia/Kolkata');
                })
                ->withCommand('schedule-check', 'wait for the scheduled task, print when it ran', \App\ScheduleCheck::run(...))
                ->create();
            PHP, $bootstrap);
        file_put_contents("{$this->folder}/bootstrap/app.php", $bootstrap);
        foreach (['NearMinuteClock', 'ScheduleCheck'] as $class) {
            copy(__DIR__ . "/../../Fixtures/schedule-app/{$class}.php", "{$this->folder}/app/{$class}.php");
        }
    }
}
