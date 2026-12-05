<?php

declare(strict_types=1);

namespace Raphp\Tests\Examples;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Raphp\Tests\Support\ChildProcess;
use Raphp\Tests\Support\Platform;

/**
 * `examples/docs-site` from source: its self-check over HTTP (every page, every link, the assets, what must not be
 * found), the static export, another docs folder, Ctrl-C while serving, and a bad command line.
 */
#[Group('slow')]
final class DocsSiteExampleTest extends TestCase
{
    private const string MAIN = __DIR__ . '/../../../examples/docs-site/main.php';

    private string $work;

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir() . '/raphp-docs-site-' . bin2hex(random_bytes(4));
        mkdir($this->work);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->work));
    }

    public function testTheSelfCheckPasses(): void
    {
        $result = (new ChildProcess())->run(self::MAIN, ['--self-check'], timeout: 60.0, readyMarker: '');

        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        $report = json_decode(substr($result->stdout, (int) strpos($result->stdout, '{')), true);
        self::assertIsArray($report);
        self::assertTrue($report['passed'] ?? null);
        self::assertIsArray($report['checks'] ?? null);
        self::assertCount(5, $report['checks']);
        self::assertStringNotContainsString('ERROR', $result->stderr);
    }

    public function testTheExportWritesEveryPageTheIndexAndTheAssets(): void
    {
        $out = "{$this->work}/site";
        $result = (new ChildProcess())->run(self::MAIN, ["--export={$out}"], timeout: 60.0, readyMarker: '');

        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertMatchesRegularExpression('/\A(\d+) pages written to /', $result->stdout);
        $pages = (int) $result->stdout;
        self::assertGreaterThan(40, $pages);
        $written = 0;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($out, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $written += $file instanceof \SplFileInfo && $file->getExtension() === 'html' ? 1 : 0;
        }
        self::assertSame($pages + 1, $written, 'every page, and index.html');
        self::assertStringContainsString('url=guide/installation.html', (string) file_get_contents("{$out}/index.html"), 'the first page in docs/site.json');
        self::assertStringStartsWith('window.raphpSearchIndex = [', (string) file_get_contents("{$out}/search-index.js"));
        self::assertFileExists("{$out}/assets/style.css");
        self::assertFileExists("{$out}/assets/search.js");
        $installation = (string) file_get_contents("{$out}/guide/installation.html");
        self::assertStringContainsString('<a href="../api/index.html">API Reference</a>', $installation, 'the list of pages, with the labels of docs/site.json');
        self::assertStringContainsString('<a href="../guide/installation.html" aria-current="page">Installation</a>', $installation);
    }

    public function testAnotherDocsFolderCanBeShown(): void
    {
        mkdir("{$this->work}/docs/guide", 0o755, true);
        file_put_contents("{$this->work}/docs/guide/README.md", "# My own docs\n\n[Design](../FRAMEWORK.md)\n");
        file_put_contents("{$this->work}/docs/FRAMEWORK.md", "# My design\n");
        file_put_contents("{$this->work}/docs/site.json", '{"sections": [{"title": "Mine", "pages": [["guide/README.md", "Home"], ["FRAMEWORK.md", "Design"]]}]}');

        $result = (new ChildProcess())->run(self::MAIN, ["--docs={$this->work}/docs", "--export={$this->work}/site"], timeout: 60.0, readyMarker: '');

        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertStringStartsWith('2 pages written', $result->stdout);
        $home = (string) file_get_contents("{$this->work}/site/guide/index.html");
        self::assertStringContainsString('<title>My own docs · Raphp</title>', $home);
        self::assertStringContainsString('<a href="../FRAMEWORK.html">Design</a>', $home);
    }

    public function testCtrlCStopsTheSiteAndItsWorker(): void
    {
        Platform::requireSignals();
        $result = (new ChildProcess())->run(self::MAIN, ['--listen=127.0.0.1:0'], [SIGINT], 30.0, 'listening on http://');

        self::assertSame(130, $result->exitCode, $result->stderr);
        self::assertStringContainsString('"type":"exited","worker":"docs"', $result->stderr);
        self::assertStringNotContainsString('ERROR', $result->stderr);
    }

    public function testABadCommandLineIsRefused(): void
    {
        foreach ([['--port=1'], ['--export='], ['--docs='], ['extra']] as $arguments) {
            $result = (new ChildProcess())->run(self::MAIN, $arguments, readyMarker: '');
            self::assertSame(2, $result->exitCode, implode(' ', $arguments));
            self::assertStringStartsWith('usage: main.php', $result->stderr);
        }
        $result = (new ChildProcess())->run(self::MAIN, ['--docs=/nonexistent/docs'], readyMarker: '');
        self::assertSame(2, $result->exitCode);
        self::assertStringContainsString('--docs: /nonexistent/docs is not a folder', $result->stderr);
    }
}
