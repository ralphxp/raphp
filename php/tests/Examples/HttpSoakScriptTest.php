<?php

declare(strict_types=1);

namespace Raphp\Tests\Examples;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Raphp\Tests\Support\ChildProcess;

/**
 * Runs `tools/bench/http-soak.php` with a few requests, so the HTTP soak (P7.2) cannot rot unnoticed: it runs to the
 * end, every request is answered, and it reports. The numbers of so short a run mean little.
 */
#[Group('slow')]
final class HttpSoakScriptTest extends TestCase
{
    public function testAShortSoakAnswersEveryRequestAndReports(): void
    {
        $result = (new ChildProcess())->run(__DIR__ . '/../../../tools/bench/http-soak.php', ['--requests=2000'], timeout: 120.0);

        self::assertFalse($result->timedOut);
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        $report = json_decode($result->stdout, true);
        self::assertIsArray($report);
        self::assertSame('pass', $report['verdict'] ?? null);
        $measured = $report['measured'] ?? null;
        self::assertIsArray($measured);
        self::assertSame(0, $measured['failures'] ?? null);
        self::assertSame(1000, $measured['requests'] ?? null); // the warm-up is at least 1,000 requests
    }
}
