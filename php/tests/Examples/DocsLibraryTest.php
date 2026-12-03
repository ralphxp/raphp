<?php

declare(strict_types=1);

namespace Raphp\Tests\Examples;

use PHPUnit\Framework\TestCase;
use Raphp\Examples\DocsSite\DocsLibrary;
use Raphp\Examples\DocsSite\Layout;
use Raphp\Examples\DocsSite\PageNotFoundException;

/**
 * `examples/docs-site`'s library on a small docs folder of its own: addresses, the order of pages, links between
 * pages, links that leave the site, headings, escaping, and a page rendered again when its file changes.
 */
final class DocsLibraryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/raphp-docs-' . bin2hex(random_bytes(4));
        mkdir("{$this->root}/guide", 0o755, true);
        mkdir("{$this->root}/protocol");
        mkdir("{$this->root}/api");
        file_put_contents("{$this->root}/guide/README.md", "# Guides\n\nSee [the runtime](runtime.md#the-kernel), [HTTP](../protocol/http.md), [the API](../api/), [design](../FRAMEWORK.md).\n");
        file_put_contents("{$this->root}/guide/runtime.md", "# The runtime\n\n## The kernel\n\nText with <script>alert(1)</script> and [a source file](../../php/src/Core/Kernel.php) and [out and back](../../guide/runtime.md) and [the web](https://example.org/x.md) and [here](#the-kernel).\n\n### Exit codes\n\n#### Too deep\n");
        file_put_contents("{$this->root}/protocol/http.md", "# HTTP\n\n[Back](../guide/README.md)\n");
        file_put_contents("{$this->root}/protocol/blobs.md", "# Blobs\n");
        file_put_contents("{$this->root}/protocol/README.md", "# Protocols\n");
        file_put_contents("{$this->root}/api/README.md", "# API reference\n");
        file_put_contents("{$this->root}/FRAMEWORK.md", "# Design\n\n[Not a page](PROGRESS.md) and [a missing guide](guide/missing.md).\n");
        file_put_contents("{$this->root}/api/Rpc.md", "# `Raphp\\Rpc`\n");
        $this->manifest([
            ['title' => 'Guides', 'pages' => [['guide/README.md', 'Overview'], ['guide/runtime.md', 'Runtime'], ['guide/missing.md', 'Not written yet']]],
            ['title' => 'Reference', 'pages' => [], 'folders' => ['protocol']],
            ['title' => 'API', 'pages' => [['api/README.md', 'API Reference']], 'folders' => ['api']],
            ['title' => 'Design', 'pages' => [['FRAMEWORK.md', 'Design']]],
        ]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** @param list<array<string, mixed>> $sections */
    private function manifest(array $sections): void
    {
        file_put_contents("{$this->root}/site.json", json_encode(['sections' => $sections]));
    }

    public function testAddressesAreTheDocsPathsWithIndexForAReadme(): void
    {
        self::assertSame('guide/index.html', DocsLibrary::address('guide/README.md'));
        self::assertSame('api/Rpc.html', DocsLibrary::address('api/Rpc.md'));
        self::assertSame('FRAMEWORK.html', DocsLibrary::address('FRAMEWORK.md'));
        self::assertSame('../api/Rpc.html', DocsLibrary::relative('guide/ui.html', 'api/Rpc.html'));
        self::assertSame('guide/ui.html', DocsLibrary::relative('FRAMEWORK.html', 'guide/ui.html'));
    }

    public function testPagesComeInTheManifestsOrderAFoldersReadmeFirstAndMissingFilesLeftOut(): void
    {
        $library = new DocsLibrary($this->root);
        $pages = $library->pages();

        self::assertSame(
            ['guide/index.html', 'guide/runtime.html', 'protocol/index.html', 'protocol/blobs.html', 'protocol/http.html', 'api/index.html', 'api/Rpc.html', 'FRAMEWORK.html'],
            array_keys($pages),
        );
        self::assertSame(['source' => 'guide/runtime.md', 'section' => 'Guides', 'label' => 'Runtime'], $pages['guide/runtime.html']);
        self::assertSame(['source' => 'protocol/http.md', 'section' => 'Reference', 'label' => 'HTTP'], $pages['protocol/http.html'], 'a folder page is labelled by its first heading');
        self::assertSame('Rpc', $pages['api/Rpc.html']['label'], 'without the Raphp namespace');
        self::assertSame('API Reference', $pages['api/index.html']['label'], 'a page listed and in a folder appears once, as listed');
        self::assertSame('guide/index.html', $library->home());
    }

    public function testAChangedManifestIsReadAgain(): void
    {
        $library = new DocsLibrary($this->root);
        self::assertCount(8, $library->pages());

        $this->manifest([['title' => 'Only', 'pages' => [['FRAMEWORK.md', 'Design']]]]);
        touch("{$this->root}/site.json", time() + 5);

        self::assertSame(['FRAMEWORK.html'], array_keys($library->pages()));
        self::assertSame('FRAMEWORK.html', $library->home());
    }

    public function testAMissingOrMalformedManifestIsAnErrorThatSaysWhatIsExpected(): void
    {
        foreach ([
            [null, 'site.json is missing or is not {"sections": [...]}'],
            ['{"sections": 3}', 'site.json is missing or is not {"sections": [...]}'],
            ['{"sections": [{"pages": []}]}', 'site.json: a section is {"title": "...", "pages": [[file, label], ...], "folders": [...]}'],
            ['{"sections": [{"title": "A", "pages": [["a.txt", "A"]]}]}', 'site.json: a page in "A" is ["file.md", "label"]'],
            ['{"sections": [{"title": "A", "pages": [["a.md"]]}]}', 'site.json: a page in "A" is ["file.md", "label"]'],
        ] as [$json, $message]) {
            @unlink("{$this->root}/site.json");
            if ($json !== null) {
                file_put_contents("{$this->root}/site.json", $json);
            }
            try {
                (new DocsLibrary($this->root))->pages();
                self::fail("accepted: {$json}");
            } catch (\RuntimeException $error) {
                self::assertSame($message, $error->getMessage());
            }
        }
        file_put_contents("{$this->root}/site.json", '{"sections": [{"title": "A", "pages": [["missing.md", "M"]]}]}');
        try {
            (new DocsLibrary($this->root))->home();
            self::fail('a site with no page has a home');
        } catch (\RuntimeException $error) {
            self::assertSame('site.json lists no page that exists', $error->getMessage());
        }
    }

    public function testLinksToOtherPagesPointAtThemAndKeepTheirFragment(): void
    {
        $library = new DocsLibrary($this->root);
        $html = $library->page('guide/index.html')['html'];

        self::assertStringContainsString('<a href="../guide/runtime.html#the-kernel">the runtime</a>', $html);
        self::assertStringContainsString('<a href="../protocol/http.html">HTTP</a>', $html);
        self::assertStringContainsString('<a href="../api/index.html">the API</a>', $html, 'a folder is its README');
        self::assertStringContainsString('<a href="../FRAMEWORK.html">design</a>', $html);
        self::assertStringContainsString('<a href="../guide/index.html">Back</a>', $library->page('protocol/http.html')['html']);
    }

    public function testLinksThatLeaveTheSiteBecomeTextAndWebLinksStay(): void
    {
        $library = new DocsLibrary($this->root);
        $runtime = $library->page('guide/runtime.html')['html'];

        self::assertStringContainsString(' and a source file and out and back and ', $runtime, 'a path that leaves the docs folder is not a page, even if it comes back to the name of one');
        self::assertStringNotContainsString('Kernel.php', $runtime);
        self::assertStringContainsString('<a href="https://example.org/x.md">the web</a>', $runtime);
        self::assertStringContainsString('<a href="#the-kernel">here</a>', $runtime);
        $framework = $library->page('FRAMEWORK.html')['html'];
        self::assertStringContainsString('Not a page and a missing guide', $framework);
        self::assertStringNotContainsString('<a href="PROGRESS', $framework);
    }

    public function testRawHtmlIsShownAsTextNeverRun(): void
    {
        $html = (new DocsLibrary($this->root))->page('guide/runtime.html')['html'];

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testATitleAndTheHeadingsToLevelThreeWithTheirAnchors(): void
    {
        $page = (new DocsLibrary($this->root))->page('guide/runtime.html');

        self::assertSame('The runtime', $page['title']);
        self::assertSame('Guides', $page['section']);
        self::assertSame([['The kernel', 'guide/runtime.html#the-kernel'], ['Exit codes', 'guide/runtime.html#exit-codes']], $page['headings']);
        self::assertStringContainsString('id="the-kernel"', $page['html']);
    }

    public function testAnUnknownAddressIsNotFound(): void
    {
        $library = new DocsLibrary($this->root);
        foreach (['guide/missing.html', '../composer.json', 'guide/../../etc/passwd', 'PROGRESS.html', ''] as $address) {
            try {
                $library->page($address);
                self::fail("{$address} was found");
            } catch (PageNotFoundException $missing) {
                self::assertSame("no page {$address}", $missing->getMessage());
            }
        }
    }

    public function testAPageIsRenderedAgainWhenItsFileChanges(): void
    {
        $library = new DocsLibrary($this->root);
        self::assertSame('HTTP', $library->page('protocol/http.html')['title']);

        file_put_contents("{$this->root}/protocol/http.md", "# HTTP, changed\n");
        touch("{$this->root}/protocol/http.md", time() + 5); // PHP's stat cache must not hide it

        self::assertSame('HTTP, changed', $library->page('protocol/http.html')['title']);
    }

    public function testTheSearchIndexHoldsEveryPagesTextWithoutMarkup(): void
    {
        $index = (new DocsLibrary($this->root))->index();

        self::assertCount(8, $index);
        self::assertSame('guide/runtime.html', $index[1]['url']);
        self::assertSame('The runtime', $index[1]['title']);
        self::assertStringContainsString('Text with <script>alert(1)</script> and a source file', $index[1]['text'], 'plain text; the page escapes it');
        self::assertStringNotContainsString('#', $index[1]['text'], 'no permalink symbols');
    }

    public function testTheLayoutListsThePagesMarksTheCurrentOneAndEscapesTheTitle(): void
    {
        $library = new DocsLibrary($this->root);
        $page = $library->page('guide/runtime.html');
        $page['title'] = 'A <b> title';

        $html = (new Layout())->page('guide/runtime.html', $page, $library->pages());

        self::assertStringContainsString('<title>A &lt;b&gt; title · Raphp</title>', $html);
        self::assertStringContainsString('<a href="../guide/runtime.html" aria-current="page">Runtime</a>', $html);
        self::assertStringContainsString('<a href="../FRAMEWORK.html">Design</a>', $html);
        self::assertStringContainsString('<a class="brand" href="../guide/index.html">', $html, 'the first page is home');
        self::assertStringContainsString('<details open><summary>Guides</summary>', $html);
        self::assertStringContainsString('<details><summary>Reference</summary>', $html);
        self::assertStringContainsString('<li><a href="#exit-codes">Exit codes</a></li>', $html);
        self::assertStringContainsString('href="../assets/style.css"', $html);
        self::assertStringNotContainsString('onsubmit', $html, 'no inline script: the pages are served with script-src self');
    }
}
