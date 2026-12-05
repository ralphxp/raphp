<?php

declare(strict_types=1);

namespace Raphp\Tests\Examples;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Raphp\Tests\Support\ChildProcess;
use Raphp\Tests\Support\ChildResult;
use Raphp\Tests\Support\Platform;
use Raphp\Tests\Support\WorkerFixture;

/**
 * The standalone binary (plans P6.3 and P6.4): `build/binary/build.sh` combines `micro.sfx` with the phar of
 * hello-gui, and the binary runs with no PHP on the PATH, its worker being the binary itself started again.
 *
 * It needs the PHP build (`build/php/build.sh`), which lives outside the project: set RAPHP_PHP_BUILD_DIR (and
 * RAPHP_MICRO if its micro.sfx is elsewhere). Without them the test is skipped and says why.
 */
#[Group('slow')]
final class BinaryBuildTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    private string $folder = '';

    protected function setUp(): void
    {
        $work = getenv('RAPHP_PHP_BUILD_DIR');
        if (!is_string($work) || $work === '' || !is_dir($work)) {
            self::markTestSkipped('RAPHP_PHP_BUILD_DIR is not set: the binary needs the PHP build (docs/build/binary.md)');
        }
        if (!is_file(self::ROOT . '/build/cache/box.phar') || !is_file(self::ROOT . '/shim/target/release/libraphp.so')) {
            self::markTestSkipped('Box or the release shim (make shim) is missing');
        }
        // The binary must be somewhere programs can run: the build directory is (build/php/build.sh checks it).
        $this->folder = $work . '/test-binary-' . bin2hex(random_bytes(4));
        mkdir($this->folder);

        exec('RAPHP_EMBED_SHIM=' . escapeshellarg(self::ROOT . '/shim/target/release/libraphp.so') . ' bash ' . escapeshellarg(self::ROOT . '/build/phar/build.sh') . ' 2>&1', $output, $code);
        self::assertSame(0, $code, implode("\n", $output));
        exec('bash ' . escapeshellarg(self::ROOT . '/build/binary/build.sh') . ' ' . escapeshellarg(self::ROOT . '/dist/hello-gui.phar') . ' ' . escapeshellarg("{$this->folder}/hello-gui") . ' 2>&1', $output, $code);
        self::assertSame(0, $code, implode("\n", $output));
        // Through a tiny wrapper with no PHP on the PATH: the binary is the only PHP there is.
        file_put_contents("{$this->folder}/run.php", '<?php pcntl_exec($argv[1], array_slice($argv, 2), ["PATH" => "/nonexistent", "HOME" => sys_get_temp_dir()]);');
    }

    protected function tearDown(): void
    {
        if ($this->folder !== '') {
            exec('rm -rf ' . escapeshellarg($this->folder));
        }
    }

    public function testTheBinaryRunsWithoutPhpAndStartsItselfAsItsWorker(): void
    {
        Platform::requireSignals();
        $result = $this->runBinary([SIGTERM]);

        self::assertSame(143, $result->exitCode, $result->stderr);
        self::assertMatchesRegularExpression('/"type":"ready","worker":"files","pid":\d+/', $result->stderr, 'the worker, the binary started again, said hello');
        self::assertStringContainsString('the shim is loaded {"from":"memory"}', $result->stderr, 'one file: the shim from inside the binary (P6.5)');
        self::assertSame(['hello-gui', 'run.php'], array_values(array_diff((array) scandir($this->folder), ['.', '..'])), 'nothing beside the binary');
        $closed = strpos($result->stderr, 'the UI is closed');
        $draining = strpos($result->stderr, '"type":"draining"');
        self::assertIsInt($closed);
        self::assertIsInt($draining);
        self::assertLessThan($draining, $closed);
        self::assertStringNotContainsString('ERROR', $result->stderr);
    }

    /** P6.4: a master killed outright (no shutdown at all) does not leave its worker behind, in the binary too. */
    public function testAWorkerDoesNotOutliveAMasterKilledWithSigkill(): void
    {
        Platform::requireSignals();
        $result = $this->runBinary([SIGKILL]);

        self::assertNull($result->exitCode, 'killed by a signal');
        $found = preg_match('/"type":"ready","worker":"files","pid":(\d+)/', $result->stderr, $match);
        self::assertSame(1, $found, $result->stderr);
        $worker = (int) $match[1];
        self::assertGreaterThan(0, $worker);
        $deadline = microtime(true) + 2.0;
        while (WorkerFixture::isAlive($worker) && microtime(true) < $deadline) {
            usleep(10_000);
        }
        self::assertFalse(WorkerFixture::isAlive($worker), 'the worker ended with its master (parent-death signal, end of its channel)');
    }

    /**
     * @param list<int> $signals sent once the worker is ready
     */
    private function runBinary(array $signals): ChildResult
    {
        return (new ChildProcess())->run("{$this->folder}/run.php", ["{$this->folder}/hello-gui", '--headless', '--path=' . $this->folder], $signals, 30.0, '"type":"ready"', readyOnStderr: true);
    }
}
