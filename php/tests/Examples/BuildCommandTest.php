<?php

declare(strict_types=1);

namespace Raphp\Tests\Examples;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Raphp\Tests\Support\ChildProcess;
use Raphp\Tests\Support\Platform;

/**
 * The build command (plan P6.6): `build/raphp-build.sh --app=DIR --layout=single|bundle|phar`. What it refuses, the
 * phar layout, and the bundle layout run for real (the single file is BinaryBuildTest's).
 */
#[Group('slow')]
final class BuildCommandTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    private string $out = '';

    protected function setUp(): void
    {
        if (!is_file(self::ROOT . '/build/cache/box.phar') || !is_file(self::ROOT . '/shim/target/release/libraphp.so')) {
            self::markTestSkipped('Box or the release shim (make shim) is missing');
        }
        $this->out = sys_get_temp_dir() . '/raphp-build-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if ($this->out !== '') {
            exec('rm -rf ' . escapeshellarg($this->out));
        }
    }

    public function testItRefusesWhatItCannotBuildAndSaysWhy(): void
    {
        // Inside the repository (the command takes a relative --app), in the ignored build cache.
        $relative = 'build/cache/test-bad-' . bin2hex(random_bytes(4));
        $bad = self::ROOT . '/' . $relative;
        mkdir("{$bad}/app", 0o755, true);
        file_put_contents("{$bad}/app/build.json", '{"name": "../escape", "entry": "main.php"}');

        try {
            foreach ([
                [[], '--app is required'],
                [['--app=examples/hello-gui', '--layout=zip'], '--layout is single, bundle or phar'],
                [['--app=php/src'], 'no php/src/build.json'],
                [['--whatever'], 'usage: raphp-build.sh'],
            ] as [$arguments, $message]) {
                [$code, $output] = $this->build($arguments, []);
                self::assertSame(2, $code, $output);
                self::assertStringContainsString($message, $output);
            }
            [$code, $output] = $this->build(["--app={$relative}/app"], []);
            self::assertSame(2, $code, $output);
            self::assertStringContainsString('"name" must be a plain file name', $output, 'a name that would write outside the output folder');
            // P8.4: a package without its shim would load whatever lies next to it; only RAPHP_EMBED_SHIM=none packs none.
            [$code, $output] = $this->build(['--app=examples/hello-gui', '--layout=phar'], ['RAPHP_EMBED_SHIM' => '/nonexistent/libraphp.so']);
            self::assertSame(2, $code, $output);
            self::assertStringContainsString('no shim at /nonexistent/libraphp.so', $output);
            foreach (['..', '.'] as $dots) {   // P8.4: a bundle would remove "$out/.." first
                file_put_contents("{$bad}/app/build.json", json_encode(['name' => $dots, 'entry' => 'main.php']));
                [$code, $output] = $this->build(["--app={$relative}/app", '--layout=bundle'], []);
                self::assertSame(2, $code, $output);
                self::assertStringContainsString('"name" must be a plain file name', $output, "the name {$dots}");
            }
            // build.json "include": plain paths of the repository only, never the package's own parts, no links.
            file_put_contents("{$bad}/app/main.php", '<?php');
            mkdir("{$bad}/linked");
            symlink('/etc', "{$bad}/linked/etc");
            symlink('/etc', "{$bad}/link");
            foreach ([
                ['/etc', 'holds plain relative paths'],
                ['../outside', 'holds plain relative paths'],
                ['docs/../..', 'holds plain relative paths'],
                ['docs//guide', 'holds plain relative paths'],
                ['vendor', 'cannot hold vendor'],
                ['php/src', 'cannot hold php/src'],
                ['composer.json', 'cannot hold composer.json'],
                ['docs/nonexistent', 'is not a file or folder of the repository'],
                ["{$relative}/link", 'is not a file or folder of the repository'],
                ["{$relative}/linked", 'holds a symbolic link'],
            ] as [$path, $message]) {
                file_put_contents("{$bad}/app/build.json", json_encode(['name' => 'app', 'entry' => 'main.php', 'include' => [$path]]));
                [$code, $output] = $this->build(["--app={$relative}/app", '--layout=phar'], ['RAPHP_EMBED_SHIM' => 'none']);
                self::assertSame(2, $code, $output);
                self::assertStringContainsString($message, $output, "include {$path}");
            }
            // build.json "require": development packages only (D97); Raphp's own requirements are there already.
            foreach ([['psr/log'], ['nobody/nothing'], 'league/commonmark'] as $required) {
                file_put_contents("{$bad}/app/build.json", json_encode(['name' => 'app', 'entry' => 'main.php', 'require' => $required]));
                [$code, $output] = $this->build(["--app={$relative}/app", '--layout=phar'], ['RAPHP_EMBED_SHIM' => 'none']);
                self::assertSame(2, $code, $output);
                self::assertStringContainsString('"require" holds development packages of composer.json', $output, 'require ' . json_encode($required));
            }
            [$code, $output] = $this->build(['--app=examples/hello-gui', '--layout=single'], ['RAPHP_PHP_BUILD_DIR' => '']);
            self::assertNotSame(0, $code);
            self::assertStringContainsString('RAPHP_PHP_BUILD_DIR', $output);
        } finally {
            exec('rm -rf ' . escapeshellarg($bad));
        }
    }

    public function testThePharLayoutCarriesTheShim(): void
    {
        [$code, $output] = $this->build(['--app=examples/hello-gui', '--layout=phar', "--out={$this->out}"], ['RAPHP_EMBED_SHIM' => self::ROOT . '/shim/target/release/libraphp.so']);

        self::assertSame(0, $code, $output);
        $phar = "{$this->out}/hello-gui.phar";
        self::assertFileExists($phar);
        self::assertFileExists("phar://{$phar}/shim/lib/libraphp.so");
        self::assertSame(hash_file('sha256', self::ROOT . '/shim/target/release/libraphp.so'), trim((string) file_get_contents("phar://{$phar}/shim/lib/libraphp.so.sha256")));
        self::assertFileExists("phar://{$phar}/examples/hello-gui/main.php");
        self::assertFileDoesNotExist("phar://{$phar}/vendor/phpunit");
    }

    public function testWhatBuildJsonIncludesIsPackedAtTheSamePathAndNothingElse(): void
    {
        [$code, $output] = $this->build(['--app=examples/docs-site', '--layout=phar', "--out={$this->out}"], ['RAPHP_EMBED_SHIM' => 'none']);

        self::assertSame(0, $code, $output);
        $phar = "{$this->out}/docs-site.phar";
        foreach (['docs/guide/README.md', 'docs/api/Rpc.md', 'docs/protocol/http.md', 'docs/BLOCKING_CALLS.md', 'docs/FRAMEWORK.md'] as $file) {
            self::assertFileEquals(self::ROOT . "/{$file}", "phar://{$phar}/{$file}");
        }
        self::assertFileDoesNotExist("phar://{$phar}/docs/PROGRESS.md");
        self::assertFileExists("phar://{$phar}/vendor/league/commonmark/composer.json", 'build.json "require" brings in a development package (D97)');
        self::assertFileDoesNotExist("phar://{$phar}/vendor/amphp", 'the benchmark\'s development packages stay out');
        self::assertFileDoesNotExist("phar://{$phar}/shim/lib/libraphp.so.sha256", 'RAPHP_EMBED_SHIM=none packs no shim');
    }

    public function testASkeletonApplicationIsPackedWithTheLauncherAndWithoutItsDotEnv(): void
    {
        Platform::requireSignals();
        $relative = 'build/cache/test-skeleton-' . bin2hex(random_bytes(4));
        $folder = self::ROOT . "/{$relative}";
        mkdir($folder, 0o755, true);
        try {
            exec('cp -r ' . escapeshellarg(self::ROOT . '/project/web') . ' ' . escapeshellarg("{$folder}/app"));
            file_put_contents("{$folder}/app/.env", "APP_NAME=secret-machine-value\n");
            file_put_contents("{$folder}/app/build.json", '{"name": "with-env", "env": true}');
            [$code, $output] = $this->build(["--app={$relative}/app", '--layout=phar', "--out={$this->out}"], ['RAPHP_EMBED_SHIM' => 'none']);
            self::assertSame(0, $code, $output);
            self::assertStringEqualsFile("phar://{$this->out}/with-env.phar/{$relative}/app/.env", "APP_NAME=secret-machine-value\n", 'packed when build.json asks');
            file_put_contents("{$folder}/app/build.json", '{"name": "app", "env": "yes"}');
            [$code, $output] = $this->build(["--app={$relative}/app", '--layout=phar', "--out={$this->out}"], ['RAPHP_EMBED_SHIM' => 'none']);
            self::assertSame([2, 'build.json: "env" is true or false'], [$code, $output]);
            exec('cp ' . escapeshellarg(self::ROOT . '/project/web/build.json') . ' ' . escapeshellarg("{$folder}/app/build.json"));
            [$code, $output] = $this->build(["--app={$relative}/app", '--layout=phar', "--out={$this->out}"], ['RAPHP_EMBED_SHIM' => 'none']);
            self::assertSame(0, $code, $output);
        } finally {
            exec('rm -rf ' . escapeshellarg($folder));
        }
        $phar = "{$this->out}/app.phar";
        self::assertFileExists("phar://{$phar}/raphp-main.php", 'the launcher is the entry');
        self::assertFileExists("phar://{$phar}/{$relative}/app/routes/web.php");
        self::assertFileDoesNotExist("phar://{$phar}/{$relative}/app/.env", '.env is left out unless build.json asks');

        $help = (new ChildProcess())->run($phar, ['help'], readyMarker: '');
        self::assertSame(0, $help->exitCode, $help->stderr);
        self::assertStringStartsWith('usage: raphp', $help->stdout);
        putenv('APP_LISTEN=127.0.0.1:0');
        try {
            $served = (new ChildProcess())->run($phar, [], [SIGINT], 30.0, 'listening on http://127.0.0.1:');
        } finally {
            putenv('APP_LISTEN');
        }
        self::assertSame(130, $served->exitCode, 'with no command the package serves: ' . $served->stderr);
    }

    public function testTheWebAppPharPassesItsSelfCheckWithItsWorkers(): void
    {
        [$code, $output] = $this->build(['--app=examples/web-app', '--layout=phar', "--out={$this->out}"], ['RAPHP_EMBED_SHIM' => 'none']);
        self::assertSame(0, $code, $output);

        $result = (new ChildProcess())->run("{$this->out}/web-app.phar", ['self-check'], timeout: 60.0, readyMarker: '');
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        self::assertStringContainsString('"passed": true', $result->stdout);
        self::assertMatchesRegularExpression('/"type":"started","worker":"passwords-2"/', $result->stderr, 'the workers are the phar started again');
    }

    public function testTheWebAppAsOneExecutablePassesItsSelfCheck(): void
    {
        $work = getenv('RAPHP_PHP_BUILD_DIR');
        if (!is_string($work) || $work === '' || !is_dir($work)) {
            self::markTestSkipped('RAPHP_PHP_BUILD_DIR is not set: an executable needs the PHP build (docs/build/build.md)');
        }
        $this->out = "{$work}/test-single-" . bin2hex(random_bytes(4)); // somewhere programs can run
        [$code, $output] = $this->build(['--app=examples/web-app', '--layout=single', "--out={$this->out}"], ['RAPHP_EMBED_SHIM' => 'none']);
        self::assertSame(0, $code, $output);

        exec(escapeshellarg("{$this->out}/web-app") . ' self-check 2>&1', $lines, $exit);
        self::assertSame(0, $exit, implode("\n", $lines));
        self::assertStringContainsString('"passed": true', implode("\n", $lines));
    }

    public function testTheBundleLayoutRunsWithItsShimBesideIt(): void
    {
        Platform::requireSignals();
        $work = getenv('RAPHP_PHP_BUILD_DIR');
        if (!is_string($work) || $work === '' || !is_dir($work)) {
            self::markTestSkipped('RAPHP_PHP_BUILD_DIR is not set: an executable needs the PHP build (docs/build/build.md)');
        }
        $this->out = "{$work}/test-bundle-" . bin2hex(random_bytes(4)); // somewhere programs can run

        [$code, $output] = $this->build(['--app=examples/hello-gui', '--layout=bundle', "--out={$this->out}"], ['RAPHP_EMBED_SHIM' => self::ROOT . '/shim/target/release/libraphp.so']);
        self::assertSame(0, $code, $output);
        self::assertSame(['hello-gui', 'libraphp.so'], array_values(array_diff((array) scandir("{$this->out}/hello-gui"), ['.', '..'])));

        file_put_contents("{$this->out}/run.php", '<?php pcntl_exec($argv[1], array_slice($argv, 2), ["PATH" => "/nonexistent", "HOME" => sys_get_temp_dir()]);');
        $result = (new ChildProcess())->run("{$this->out}/run.php", ["{$this->out}/hello-gui/hello-gui", '--headless', "--path={$this->out}"], [SIGTERM], 30.0, '"type":"ready"', readyOnStderr: true);

        self::assertSame(143, $result->exitCode, $result->stderr);
        self::assertStringContainsString('the shim is loaded {"from":"beside"}', $result->stderr);
        self::assertStringNotContainsString('ERROR', $result->stderr);
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     *
     * @return array{int, string}
     */
    private function build(array $arguments, array $environment): array
    {
        $prefix = '';
        foreach ($environment as $name => $value) {
            $prefix .= $name . '=' . escapeshellarg($value) . ' ';
        }
        exec($prefix . 'bash ' . escapeshellarg(self::ROOT . '/build/raphp-build.sh') . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $code);

        return [$code, implode("\n", $output)];
    }
}
