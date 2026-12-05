<?php

declare(strict_types=1);

namespace Raphp\Tests\Examples;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Raphp\Tests\Support\ChildProcess;
use Raphp\Tests\Support\Platform;

/**
 * `examples/http-server` (plan P7.5) from source: its self-check (pages, API, feed, the work in a worker, a worker
 * crash during a request and the request after it), Ctrl-C while serving, and a bad command line.
 */
#[Group('slow')]
final class HttpServerExampleTest extends TestCase
{
    private const string MAIN = __DIR__ . '/../../../examples/http-server/main.php';

    public function testTheSelfCheckPasses(): void
    {
        $result = (new ChildProcess())->run(self::MAIN, ['--self-check'], timeout: 60.0, readyMarker: '');

        self::assertFalse($result->timedOut);
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        $report = json_decode(substr($result->stdout, (int) strpos($result->stdout, '{')), true);
        self::assertIsArray($report);
        self::assertTrue($report['passed'] ?? null);
        $checks = $report['checks'] ?? null;
        self::assertIsArray($checks);
        foreach (['primes in the worker', 'the server answers while a worker counts', 'a worker crash during a request', 'the next request works, in a new worker', 'the feed tells of the job'] as $name) {
            $check = $checks[$name] ?? null;
            self::assertIsArray($check, $name);
            self::assertTrue($check['ok'] ?? null, $name);
        }
        self::assertStringContainsString(PHP_OS_FAMILY === 'Windows' ? 'exited with code' : 'killed by signal 9', $result->stderr, 'a worker really crashed'); // Windows has no signals
    }

    public function testTheSelfCheckPassesOverTls(): void
    {
        $pattern = sys_get_temp_dir() . '/raphp-http-server-*';
        $before = glob($pattern);
        $result = (new ChildProcess())->run(self::MAIN, ['--self-check', '--tls'], timeout: 60.0, readyMarker: '');

        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        self::assertMatchesRegularExpression('#listening on https://127\.0\.0\.1:\d+#', $result->stdout);
        $report = json_decode(substr($result->stdout, (int) strpos($result->stdout, '{')), true);
        self::assertIsArray($report);
        self::assertTrue($report['passed'] ?? null, 'every check, the wss:// feed included, over TLS');
        self::assertSame($before, glob($pattern), 'the certificate directory is removed');
    }

    public function testCtrlCStopsTheServerAndItsWorkersInOrder(): void
    {
        Platform::requireSignals();
        $result = (new ChildProcess())->run(self::MAIN, ['--listen=127.0.0.1:0'], [SIGINT], 30.0, 'listening on http://127.0.0.1:');

        self::assertSame(130, $result->exitCode, $result->stderr);
        self::assertMatchesRegularExpression('/"type":"exited","worker":"primes-1"/', $result->stderr);
        self::assertMatchesRegularExpression('/"type":"exited","worker":"primes-2"/', $result->stderr);
        self::assertStringNotContainsString('ERROR', $result->stderr);
    }

    public function testABadCommandLineIsRefused(): void
    {
        foreach ([['--workers=9'], ['--port=1'], ['--workers=0'], ['--tls-cert=a.pem'], ['--tls-key=a.pem'], ['--tls', '--tls-cert=a.pem', '--tls-key=b.pem']] as $arguments) {
            $result = (new ChildProcess())->run(self::MAIN, $arguments, readyMarker: '');
            self::assertSame(2, $result->exitCode, implode(' ', $arguments));
            self::assertStringStartsWith('usage: main.php', $result->stderr);
        }

        $result = (new ChildProcess())->run(self::MAIN, ['--tls-cert=/nonexistent/c.pem', '--tls-key=/nonexistent/k.pem'], readyMarker: '');
        self::assertSame(2, $result->exitCode);
        self::assertStringContainsString('the TLS certificate "/nonexistent/c.pem" cannot be read', $result->stderr);
    }
}
