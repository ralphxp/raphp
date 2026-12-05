<?php

declare(strict_types=1);

namespace Raphp\Tests\Examples;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Raphp\Tests\Support\ChildProcess;
use Raphp\Tests\Support\Platform;

/**
 * `examples/web-app` (plan P9.8; in the skeleton since P11.1, run by `bin/raphp`) from source: its self-check (sign-up, login, a validated form with CSRF, a session
 * message, signed links, API tokens, request ids), Ctrl-C while serving, and a bad command line or key.
 */
#[Group('slow')]
final class WebAppExampleTest extends TestCase
{
    private const string RAPHP = __DIR__ . '/../../../bin/raphp';

    private const string APP = '--app=' . __DIR__ . '/../../../examples/web-app';

    protected function tearDown(): void
    {
        putenv('APP_KEY');
    }

    public function testTheSelfCheckPasses(): void
    {
        $result = (new ChildProcess())->run(self::RAPHP, ['self-check', self::APP], timeout: 60.0, readyMarker: '');

        self::assertFalse($result->timedOut);
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        $report = json_decode(substr($result->stdout, (int) strpos($result->stdout, '{')), true);
        self::assertIsArray($report);
        self::assertTrue($report['passed'] ?? null);
        $checks = $report['checks'] ?? null;
        self::assertIsArray($checks);
        self::assertCount(15, $checks);
        foreach (['a form without its CSRF token is refused', 'sign-up logs in with a new session id', 'a changed signed link is refused', 'the API answers with the token, not without', 'the handler sees the request id it answers with'] as $name) {
            $check = $checks[$name] ?? null;
            self::assertIsArray($check, $name);
            self::assertTrue($check['ok'] ?? null, $name);
        }
        self::assertMatchesRegularExpression('/span password\.hash \{"trace":"[0-9a-f]{32}","span":"[0-9a-f]{16}","parent":"[0-9a-f]{16}","ms":/', $result->stderr, 'hashed in a span of the request');
        self::assertStringContainsString('no APP_KEY: a key was made for this run', $result->stderr);
        self::assertStringNotContainsString('ERROR', $result->stderr);
    }

    public function testCtrlCStopsTheServerAndItsWorkers(): void
    {
        Platform::requireSignals();
        putenv('APP_KEY=' . sodium_bin2base64(random_bytes(32), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING));
        $result = (new ChildProcess())->run(self::RAPHP, ['serve', self::APP, '--listen=127.0.0.1:0'], [SIGINT], 30.0, 'listening on http://127.0.0.1:');

        self::assertSame(130, $result->exitCode, $result->stderr);
        self::assertMatchesRegularExpression('/"type":"exited","worker":"passwords-1"/', $result->stderr);
        self::assertMatchesRegularExpression('/"type":"exited","worker":"passwords-2"/', $result->stderr);
        self::assertStringNotContainsString('no APP_KEY', $result->stderr, 'the key from the environment');
        self::assertStringNotContainsString('ERROR', $result->stderr);
    }

    public function testABadCommandLineOrKeyIsRefused(): void
    {
        foreach ([[['serve', '--workers=2'], "usage: raphp serve [--listen=HOST:PORT]\n"], [['self-check', 'extra'], "usage: raphp self-check\n"]] as [$arguments, $usage]) {
            $result = (new ChildProcess())->run(self::RAPHP, [...$arguments, self::APP], readyMarker: '');
            self::assertSame(2, $result->exitCode, implode(' ', $arguments));
            self::assertSame($usage, $result->stderr);
        }
        foreach (['short', 'not base64 !!!'] as $key) {
            putenv("APP_KEY={$key}");
            $result = (new ChildProcess())->run(self::RAPHP, ['self-check', self::APP], readyMarker: '');
            self::assertSame(1, $result->exitCode, $key);
            self::assertStringStartsWith("raphp: Invalid configuration (APP_KEY):\n  - it is 32 bytes in base64url", $result->stderr);
            self::assertStringNotContainsString($key, $result->stderr, 'the key itself is not shown');
        }
    }
}
