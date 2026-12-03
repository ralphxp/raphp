<?php

declare(strict_types=1);

namespace Raphp\Tests\Tools;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Raphp\Tests\Support\Command;

/**
 * The HTTP benchmark of plan P10.1: `tools/bench/http-compare.php` run briefly against the three modes of
 * `http-target.php`. Checks that every mode answers every endpoint (only answers of 200 are counted, and the harness
 * stops if a server dies), that each row carries its numbers, and that bad options are refused. Needs `oha`.
 */
#[Group('slow')]
final class HttpBenchTest extends TestCase
{
    private const SCRIPT = __DIR__ . '/../../../tools/bench/http-compare.php';

    public function testEveryModeAnswersEveryEndpoint(): void
    {
        $this->needOha();
        $data = $this->compare(['--servers=raw,amp,raphp', '--endpoints=hello,wait,cpu,missing', '--seconds=1', '--runs=3']);
        self::assertSame(3, $data['runs']);
        self::assertIsArray($data['results']);
        self::assertCount(12, $data['results']);
        $seen = [];
        foreach ($data['results'] as $row) {
            self::assertIsArray($row);
            self::assertIsString($row['server']);
            self::assertIsString($row['endpoint']);
            $what = $row['server'] . ' ' . $row['endpoint'];
            $seen[] = $what;
            $runs = $row['runs'];
            self::assertIsArray($runs);
            self::assertCount(3, $runs, $what);
            self::assertGreaterThan(10, $row['rss_mib'], $what);
            self::assertIsNumeric($row['kib_per_idle_connection'], $what);
            if ($row['endpoint'] === 'missing') {
                self::assertSame(0, $row['ok'], $what . ': a 404 is not a success');
                self::assertGreaterThan(0, $row['other_status'], $what);
                self::assertEquals(0, $row['requests_per_second'], $what);
                self::assertNull($row['cpu_us_per_request'], $what);

                continue;
            }
            self::assertGreaterThan(0, $row['ok'], $what);
            self::assertSame(0, $row['other_status'], $what);
            self::assertGreaterThan(0, $row['cpu_us_per_request'], $what);
            self::assertTrue($runs[0] <= $runs[1] && $runs[1] <= $runs[2], $what . ': runs sorted');
            self::assertSame($runs[1], $row['requests_per_second'], $what . ': the median is the middle run');
            if ($row['endpoint'] === 'wait') {
                self::assertGreaterThanOrEqual(50, $row['p50_ms'], $what . ': the wait is 50 ms');
            }
        }
        $expected = [];
        foreach (['raw', 'amp', 'raphp'] as $server) {
            foreach (['hello', 'wait', 'cpu', 'missing'] as $endpoint) {
                $expected[] = "{$server} {$endpoint}";
            }
        }
        self::assertSame($expected, $seen);
    }

    /**
     * Runs the comparison briefly with these options and returns its JSON.
     *
     * @param list<string> $options
     *
     * @return array<array-key, mixed>
     */
    private function compare(array $options): array
    {
        $json = sys_get_temp_dir() . '/raphp-bench-' . bin2hex(random_bytes(6)) . '.json';
        try {
            [$code, $out, $err] = Command::run([PHP_BINARY, self::SCRIPT, ...$options, '--warmup=0', '--connections=4', '--idle=20', "--json={$json}"]);
            self::assertSame(0, $code, $out . $err);
            self::assertStringContainsString('median run', $out);
            $data = json_decode((string) file_get_contents($json), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            @unlink($json);
        }
        self::assertIsArray($data);

        return $data;
    }

    public function testRefusesUnknownOptions(): void
    {
        foreach (['--servers=nginx', '--endpoints=slow', '--fast'] as $option) {
            [$code, , $err] = Command::run([PHP_BINARY, self::SCRIPT, $option]);
            self::assertSame(2, $code, $option);
            self::assertStringStartsWith('http-compare: ', $err, $option);
        }
    }

    public function testTargetRefusesAnUnknownMode(): void
    {
        [$code, , $err] = Command::run([PHP_BINARY, __DIR__ . '/../../../tools/bench/http-target.php', '--mode=nginx']);
        self::assertSame(2, $code);
        self::assertStringContainsString('raw, amp or raphp', $err);
    }

    private function needOha(): void
    {
        foreach ([...explode(PATH_SEPARATOR, (string) getenv('PATH')), getenv('HOME') . '/.cargo/bin'] as $dir) {
            if ($dir !== '' && is_executable("{$dir}/oha")) {
                return;
            }
        }
        self::markTestSkipped('oha is not installed (cargo install oha)');
    }
}
