<?php

declare(strict_types=1);

namespace Raphp\Tests\Examples;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Raphp\Tests\Support\ChildProcess;

/**
 * Runs `tools/bench/ui-soak.php` with a few events, with the test build of the shim, so the UI soak (P4.8, R20)
 * cannot rot unnoticed. The numbers of so short a run mean little; that it runs to the end and reports does.
 */
#[Group('slow')]
final class UiSoakScriptTest extends TestCase
{
    public function testAShortSoakRunsToTheEndAndReports(): void
    {
        $library = __DIR__ . '/../../../shim/target/debug/libraphp.so';
        if (!is_file($library)) {
            self::markTestSkipped('the test build of the shim does not exist: run make shim-test');
        }

        $result = (new ChildProcess())->run(__DIR__ . '/../../../tools/bench/ui-soak.php', ['--events=1500', "--library={$library}"], timeout: 120.0);

        self::assertFalse($result->timedOut);
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        $report = json_decode($result->stdout, true);
        self::assertIsArray($report);
        self::assertSame('pass', $report['verdict'] ?? null);
        self::assertGreaterThanOrEqual(1500, $report['events measured'] ?? 0);
        self::assertGreaterThan(0, $report['progress reports'] ?? 0, 'the worker streamed progress');
        self::assertSame('', $result->stderr);
    }
}
