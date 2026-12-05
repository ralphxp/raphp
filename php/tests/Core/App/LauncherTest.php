<?php

declare(strict_types=1);

namespace Raphp\Tests\Core\App;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Raphp\Core\App;
use Raphp\Core\App\Launcher;
use Raphp\Tests\Support\ChildProcess;
use Raphp\Tests\Support\Platform;

/**
 * The `raphp` command (P11.1, D99): an application of `bootstrap/app.php`, `routes/web.php`, `config/app.php` and
 * `.env`, with a controller and a pool of workers, served by `bin/raphp` with no entry script and no autoloader of its
 * own; help, and the mistakes it explains.
 */
final class LauncherTest extends TestCase
{
    private const string RAPHP = __DIR__ . '/../../../../bin/raphp';

    private const string APP = __DIR__ . '/../../Fixtures/skeleton';

    #[Group('slow')]
    public function testAnApplicationServesItsRoutesWithItsWorkers(): void
    {
        $result = (new ChildProcess())->run(self::RAPHP, ['self-check', '--app=' . self::APP, 'one'], timeout: 30.0, readyMarker: '');

        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        self::assertSame(
            ['arguments' => ['one'], '/' => [200, 'Skeleton fixture'], '/greet/ada' => [200, 'HELLO ADA'], 'POST /echo 2 KiB' => 413],
            json_decode(trim($result->stdout), true),
            'the name from .env, a controller from the container, a call to a worker started by the same launcher, the server limits given as a service',
        );
        self::assertStringNotContainsString('ERROR', $result->stderr);
    }

    #[Group('slow')]
    public function testServeRunsUntilCtrlC(): void
    {
        Platform::requireSignals();
        $result = (new ChildProcess())->run(self::RAPHP, ['serve', '--app=' . self::APP], [SIGINT], 30.0, 'listening on http://127.0.0.1:');

        self::assertSame(130, $result->exitCode, $result->stderr);
        self::assertMatchesRegularExpression('/"type":"exited","worker":"shout-2"/', $result->stderr);
    }

    public function testTheEnvironmentWinsOverDotEnv(): void
    {
        putenv('APP_NAME=from the environment');
        try {
            $app = (new Launcher())->load(self::APP);
            self::assertInstanceOf(App::class, $app);
            self::assertSame('from the environment', $app->settings->get('app.name'));
            self::assertFalse($app->settings->get('app.debug'), 'from .env, as a boolean');
        } finally {
            putenv('APP_NAME');
        }
    }

    public function testHelpListsRaphpsCommandsAndTheApplications(): void
    {
        [$code, $out, $err] = $this->launch(['help'], self::APP);
        self::assertSame(0, $code, $err);
        self::assertStringStartsWith("usage: raphp [--app=PATH] COMMAND [arguments]\n", $out);
        self::assertStringContainsString('  serve [--listen=HOST:PORT]', $out);
        self::assertMatchesRegularExpression('/^  self-check +serve, ask the routes, print a JSON report$/m', $out, 'the application of the current folder');

        [$code, $out] = $this->launch([], sys_get_temp_dir());
        self::assertSame(0, $code, 'no command is help, an application or not');
        self::assertStringNotContainsString('self-check', $out);
    }

    public function testMistakesAreExplained(): void
    {
        $empty = sys_get_temp_dir() . '/raphp-no-app-' . bin2hex(random_bytes(4));
        mkdir($empty);
        try {
            [$code, , $err] = $this->launch(['serve'], $empty);
            self::assertSame(1, $code);
            self::assertSame("raphp: {$empty} has no bootstrap/app.php: run raphp in an application's folder, or give --app=PATH\n", $err);

            mkdir("{$empty}/bootstrap");
            file_put_contents("{$empty}/bootstrap/app.php", "<?php return 42;\n");
            [$code, , $err] = $this->launch(['serve', "--app={$empty}"]);
            self::assertSame(1, $code);
            self::assertStringEndsWith('returns int, not the application (App::configure(...)->create())' . "\n", $err);

            file_put_contents("{$empty}/bootstrap/app.php", "<?php return Raphp\\Core\\App::configure(dirname(__DIR__))->create();\n");
            [$code, , $err] = $this->launch(['serve', '--listen=127.0.0.1:0', "--app={$empty}"]);
            $real = (string) realpath($empty); // as the launcher sees it: /private/var on macOS, long names on Windows
            self::assertSame([1, "raphp: {$real}/routes/web.php is not there\n"], [$code, $err]);
            mkdir("{$empty}/routes");
            file_put_contents("{$empty}/routes/web.php", "<?php return 42;\n");
            [$code, , $err] = $this->launch(['serve', '--listen=127.0.0.1:0', "--app={$empty}"]);
            self::assertSame([1, "raphp: {$real}/routes/web.php returns int, not a closure taking the Routes\n"], [$code, $err]);
        } finally {
            @unlink("{$empty}/routes/web.php");
            @rmdir("{$empty}/routes");
            @unlink("{$empty}/bootstrap/app.php");
            @rmdir("{$empty}/bootstrap");
            @rmdir($empty);
        }

        [$code, , $err] = $this->launch(['nothing', '--app=' . self::APP]);
        self::assertSame([Launcher::EXIT_USAGE, "raphp: no command nothing (raphp help lists them)\n"], [$code, $err]);
        [$code, , $err] = $this->launch(['serve', '--port=1', '--app=' . self::APP]);
        self::assertSame([Launcher::EXIT_USAGE, "usage: raphp serve [--listen=HOST:PORT]\n"], [$code, $err]);
        [$code, , $err] = $this->launch(['--role=worker', '--app=' . self::APP]);
        self::assertSame(Launcher::EXIT_USAGE, $code);
        self::assertStringContainsString('--name=', $err);
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string, string} the exit code, what was written out and what was written to errors
     */
    private function launch(array $arguments, ?string $cwd = null): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $code = (new Launcher($out, $err))->run(['raphp', ...$arguments], $cwd ?? (string) getcwd());
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }
}
