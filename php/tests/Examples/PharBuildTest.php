<?php

declare(strict_types=1);

namespace Raphp\Tests\Examples;

use Phar;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Raphp\Tests\Support\ChildProcess;
use Raphp\Tests\Support\Platform;

/**
 * The phar of `examples/hello-gui` (plan P6.2): `build/phar/build.sh` packs it, and the phar runs on its own, away
 * from the repository, starting its worker from inside itself (one program, two roles), and stops in order.
 */
#[Group('slow')]
final class PharBuildTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    private string $folder = '';

    protected function setUp(): void
    {
        $box = self::ROOT . '/build/cache/box.phar';
        if (!is_file($box)) {
            self::markTestSkipped('Box is not downloaded (build/cache/box.phar, see docs/build/phar.md)');
        }
        if (!is_file(self::ROOT . '/shim/target/release/libraphp.so')) {
            self::markTestSkipped('the release shim does not exist: run make shim');
        }
        $this->folder = sys_get_temp_dir() . '/raphp-phar-' . bin2hex(random_bytes(4));
        mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        if ($this->folder !== '') {
            exec('rm -rf ' . escapeshellarg($this->folder));
        }
    }

    public function testThePharIsBuiltWithoutDevelopmentPackagesAndRunsItsWorkerFromInsideItself(): void
    {
        Platform::requireSignals();
        exec('RAPHP_EMBED_SHIM=' . escapeshellarg(self::ROOT . '/shim/target/release/libraphp.so') . ' bash ' . escapeshellarg(self::ROOT . '/build/phar/build.sh') . ' 2>&1', $output, $code);
        self::assertSame(0, $code, implode("\n", $output));

        // Away from the repository: the phar alone; it carries its shim (P6.5).
        copy(self::ROOT . '/dist/hello-gui.phar', "{$this->folder}/hello-gui.phar");
        $vendors = [];
        foreach (new \DirectoryIterator('phar://' . "{$this->folder}/hello-gui.phar" . '/vendor') as $entry) {
            if ($entry->isDir() && !$entry->isDot()) {
                $vendors[] = $entry->getFilename(); // glob() does not see inside a phar
            }
        }
        self::assertNotContains('phpunit', $vendors);
        self::assertNotContains('phpstan', $vendors);
        sort($vendors);
        self::assertSame(['psr', 'revolt'], array_values(array_diff($vendors, ['composer'])), 'Revolt and the PSR interfaces only (P10.12)');

        // Run from the copy; the worker is this same phar started again with --role=worker.
        $result = (new ChildProcess())->run("{$this->folder}/hello-gui.phar", ['--headless', '--path=' . $this->folder], [SIGTERM], 30.0, '"type":"ready"', readyOnStderr: true);
        $exit = $result->exitCode;
        $text = $result->stderr;

        self::assertSame(143, $exit, $text);
        self::assertStringContainsString('"type":"ready"', $text, 'the worker started from inside the phar and said hello');
        self::assertStringContainsString('the shim is loaded {"from":"memory"}', $text, 'the shim it carries, loaded from memory');
        self::assertFileDoesNotExist("{$this->folder}/libraphp.so");
        $closed = strpos($text, 'the UI is closed');
        $draining = strpos($text, '"type":"draining"');
        self::assertIsInt($closed, $text);
        self::assertIsInt($draining, $text);
        self::assertLessThan($draining, $closed, 'the UI first, then the worker');
        self::assertStringContainsString('"type":"exited"', $text);
        self::assertStringNotContainsString('ERROR', $text);
        self::assertSame('', Phar::running(false), 'this test is not itself in a phar');
    }

    /** `--scan-once` (P6.7): the screen's scan, through the worker, with no user; the result as JSON; exit 0. */
    public function testScanOnceScansThroughTheScreenAndTheWorkerAndEnds(): void
    {
        exec('RAPHP_EMBED_SHIM=' . escapeshellarg(self::ROOT . '/shim/target/release/libraphp.so') . ' bash ' . escapeshellarg(self::ROOT . '/build/phar/build.sh') . ' 2>&1', $output, $code);
        self::assertSame(0, $code, implode("\n", $output));
        copy(self::ROOT . '/dist/hello-gui.phar', "{$this->folder}/hello-gui.phar");
        mkdir("{$this->folder}/data/a/b", 0o755, true);
        file_put_contents("{$this->folder}/data/one.txt", '12345');
        file_put_contents("{$this->folder}/data/a/b/two.txt", '123');

        $result = (new ChildProcess())->run("{$this->folder}/hello-gui.phar", ['--headless', '--scan-once', "--path={$this->folder}/data"], timeout: 30.0);

        self::assertSame(0, $result->exitCode, $result->stderr);
        $report = json_decode(trim($result->stdout), true);
        self::assertIsArray($report, $result->stdout);
        self::assertSame([2, 2, 8, false], [$report['files'] ?? null, $report['folders'] ?? null, $report['bytes'] ?? null, $report['failed'] ?? null]);
        self::assertStringStartsWith('Done', is_string($report['status'] ?? null) ? $report['status'] : '');
    }
}
