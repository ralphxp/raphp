<?php

declare(strict_types=1);

namespace Raphp\Tests\View;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Raphp\View\Html;
use Raphp\View\ViewException;
use Raphp\View\Views;
use Throwable;

/**
 * Plain PHP views (plan P11.5): compiled once at load, escaping (the OWASP cases, checked by parsing the output as a
 * browser does), layouts, sections, partials, and every mistake reported with the view's file and line.
 */
final class ViewsTest extends TestCase
{
    private string $folder = '';

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/raphp-views-' . bin2hex(random_bytes(4));
        mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->folder));
    }

    public function testAViewIsGivenItsDataAndPrintsThroughE(): void
    {
        $views = $this->views(['hello' => 'Hello, <?= $e($name) ?>! <?= $e($count) ?> <?= $e(null) ?><?= $e(false) ?><?= $e(true) ?> <?= $e(1.5) ?> <?= $e($raw("<b>safe</b>")) ?> <?= $e($stringable) ?>']);

        $html = $views->render('hello', ['name' => '<Ana & "Bo">', 'count' => 3, 'stringable' => new class implements \Stringable {
            public function __toString(): string
            {
                return "it's";
            }
        }]);
        self::assertInstanceOf(Html::class, $html);
        self::assertSame('Hello, &lt;Ana &amp; &quot;Bo&quot;&gt;! 3 1 1.5 <b>safe</b> it&apos;s', $html->html);
        self::assertSame($html->html, (string) $html);
    }

    public function testTheViewsAreReadOnceAndNamedByTheirPath(): void
    {
        file_put_contents("{$this->folder}/readme.txt", 'not a view');
        file_put_contents("{$this->folder}/broken.php.bak", '<?php if (');
        $views = $this->views(['home' => 'home', 'notes/list' => 'list', 'notes/item' => 'item', 'readme' => null]);

        self::assertSame(['home', 'notes/item', 'notes/list'], $views->names());
        self::assertTrue($views->has('notes/list'));
        self::assertFalse($views->has('notes'));
        unlink("{$this->folder}/notes/list.php");
        self::assertSame('list', $views->render('notes/list')->html, 'rendering reads no file');
    }

    public function testAResponseIsHtml(): void
    {
        $response = $this->views(['gone' => '<p>gone</p>'])->response('gone', [], 410);

        self::assertSame(410, $response->getStatus());
        self::assertSame('text/html; charset=utf-8', $response->getHeader('content-type'));
        self::assertSame('<p>gone</p>', $response->getBody()->read());
        self::assertSame(200, $this->views(['ok' => 'ok'])->response('ok')->getStatus());
    }

    public function testLayoutsSectionsAndPartials(): void
    {
        $views = $this->views([
            'layouts/base' => '<html><title><?= $e($title) ?></title><?= $yield("content") ?></html>',
            'layouts/app' => '<?php $layout("layouts/base"); ?><main><?= $yield("content") ?></main><aside><?= $yield("aside", "<none>") ?></aside><footer><?= $yield("footer") ?></footer>',
            'notes/list' => <<<'PHP'
                <?php $layout('layouts/app', ['title' => 'Notes of ' . $owner]); ?>
                <?php $section('aside'); ?><b><?= $e(count($notes)) ?> notes</b><?php $end(); ?>
                <ul><?php foreach ($notes as $note) { ?><?= $partial('notes/item', ['note' => $note]) ?><?php } ?></ul>
                PHP,
            'notes/item' => '<li><?= $e($note) ?></li>',
            'bare' => '<?php $layout("layouts/app", ["title" => "Bare"]); ?>x',
        ]);

        self::assertSame(
            "<html><title>Notes of Ana &amp; Bo</title><main><ul><li>one</li><li>&lt;two&gt;</li></ul></main><aside><b>2 notes</b></aside><footer></footer></html>",
            $views->render('notes/list', ['owner' => 'Ana & Bo', 'notes' => ['one', '<two>']])->html,
            'the layout gets the view\'s data with its own, the sections, and the view as "content"; layouts nest',
        );
        self::assertSame('<html><title>Bare</title><main>x</main><aside>&lt;none&gt;</aside><footer></footer></html>', $views->render('bare')->html, 'a default is escaped');
    }

    public function testUseAndDeclareLinesAndViewsThatEndInPhp(): void
    {
        $views = $this->views([
            'uses' => "<?php\n\ndeclare(strict_types=1);\n\nuse Raphp\\Http\\HttpStatus;\nuse Raphp\\View\\{Html,\n    Views};\n\n/** A comment. */\n?>\n<?= HttpStatus::NOT_FOUND ?> <?= \$e(new Html('<i>')) ?>",
            'code' => "<?php\n\$total = array_sum(\$numbers);\necho \$e(\$total);\n",
            'comment' => "<?= \$e('a') ?>\n<?php echo \$e('b'); // the last line is a comment",
        ]);

        self::assertSame('404 <i>', $views->render('uses')->html);
        self::assertSame('6', $views->render('code', ['numbers' => [1, 2, 3]])->html);
        self::assertSame('ab', $views->render('comment')->html, 'a view may end in a line comment');
    }

    public function testMistakesNameTheFileAndLine(): void
    {
        $views = $this->views([
            'fails' => "<?php\n\nuse Raphp\\Http\\{HttpStatus,\n    Router};\n\n?>\n<p>\n<?= \$e(intdiv(1, \$zero)) ?>\n</p>",
            'throws' => "<p>\n<?php throw new \\RuntimeException('no'); ?>\n</p>",
            'calls' => "<p>\n<?= \$partial('fails', ['zero' => 0]) ?>\n</p>",
            'nowhere' => "<?= \$partial('missing') ?>",
            'open' => "<?php \$section('aside'); ?>x",
            'closed' => "<?php \$end(); ?>",
            'array' => "<?= \$e(['no']) ?>",
            'loop' => "<?php \$layout('loop'); ?>x",
        ]);
        $level = ob_get_level();

        $error = $this->failure(static fn() => $views->render('fails', ['zero' => 0]));
        self::assertSame("{$this->folder}/fails.php:8: DivisionByZeroError: Division by zero", $error->getMessage(), 'the line in the view\'s file, past its use lines');
        self::assertInstanceOf(\DivisionByZeroError::class, $error->getPrevious());
        self::assertSame("{$this->folder}/throws.php:2: RuntimeException: no", $this->failure(static fn() => $views->render('throws'))->getMessage(), 'thrown by the view itself');
        self::assertSame($level, ob_get_level(), 'no output buffer left open');
        self::assertSame("{$this->folder}/fails.php:8: DivisionByZeroError: Division by zero", $this->failure(static fn() => $views->render('calls'))->getMessage(), 'the innermost view');
        self::assertSame("there is no view missing ({$this->folder}/missing.php)", $this->failure(static fn() => $views->render('nowhere'))->getMessage());
        self::assertSame("there is no view gone ({$this->folder}/gone.php)", $this->failure(static fn() => $views->render('gone'))->getMessage());
        self::assertSame("{$this->folder}/open.php: \$section('aside') has no \$end()", $this->failure(static fn() => $views->render('open'))->getMessage());
        self::assertSame($level, ob_get_level());
        self::assertSame('$end() without a $section() to end', $this->failure(static fn() => $views->render('closed'))->getMessage());
        self::assertSame('$e() prints text: a string, a number or a Stringable, not array', $this->failure(static fn() => $views->render('array'))->getMessage());
        self::assertStringContainsString('nest more than 16 deep', $this->failure(static fn() => $views->render('loop'))->getMessage());
        self::assertSame($level, ob_get_level());
    }

    public function testLayoutsNestSixteenDeep(): void
    {
        $chain = ['view' => '<?php $layout("l1"); ?>v'];
        for ($i = 1; $i <= 17; $i++) {
            $chain["l{$i}"] = '<?php if ($i < $last) { $layout("l" . ($i + 1), ["i" => $i + 1]); } ?>[<?= $yield("content") ?>]';
        }
        $views = $this->views($chain);

        self::assertSame(str_repeat('[', 16) . 'v' . str_repeat(']', 16), $views->render('view', ['i' => 1, 'last' => 16])->html);
        self::assertStringContainsString('the layouts of l17 nest more than 16 deep', $this->failure(static fn() => $views->render('view', ['i' => 1, 'last' => 17]))->getMessage());
    }

    public function testAViewThatDoesNotCompileStopsTheLoad(): void
    {
        file_put_contents("{$this->folder}/good.php", 'ok');
        file_put_contents("{$this->folder}/bad.php", "<p>\n<?php if ( ?>\n");
        $error = $this->failure(fn() => Views::load($this->folder));
        self::assertStringStartsWith("{$this->folder}/bad.php:2: syntax error", $error->getMessage());

        unlink("{$this->folder}/bad.php");
        file_put_contents("{$this->folder}/spaced.php", "<?php\nnamespace App\\Views;\n?>x");
        self::assertSame("{$this->folder}/spaced.php:2: a view has no namespace (write `use` lines instead)", $this->failure(fn() => Views::load($this->folder))->getMessage());
        self::assertSame("{$this->folder}/nowhere is not a folder of views", $this->failure(fn() => Views::load("{$this->folder}/nowhere"))->getMessage());
    }

    public function testDataNamesAreVariablesAndNotHelpers(): void
    {
        $views = $this->views(['v' => 'v']);
        foreach (['e', 'partial', 'yield', 'this', '__scope', '1st', 'with space'] as $name) {
            try {
                $views->render('v', [$name => 1]);
                self::fail("{$name} accepted");
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString("\"{$name}\" cannot be a view's variable", $e->getMessage());
            }
        }
        self::assertSame('v', $views->render('v', ['_ok' => 1, 'Camel9' => 2])->html);
    }

    /** @return iterable<string, array{string}> */
    public static function payloads(): iterable
    {
        // OWASP XSS Prevention and Filter Evasion cheat sheets: what must stay text wherever it is printed
        yield 'script' => ['<script>alert(1)</script>'];
        yield 'an image with onerror' => ['<img src=x onerror=alert(1)>'];
        yield 'leaving a double-quoted attribute' => ['" onmouseover="alert(1)" x="'];
        yield 'leaving a single-quoted attribute' => ["' onmouseover='alert(1)' x='"];
        yield 'closing the element' => ['"><svg onload=alert(1)>'];
        yield 'a backtick' => ['` onmouseover=alert(1) `'];
        yield 'closing a script' => ['</script><script>alert(1)</script>'];
        yield 'closing a textarea' => ['</textarea><script>alert(1)</script>'];
        yield 'an encoded entity' => ['&lt;script&gt;alert(1)&lt;/script&gt;'];
        yield 'an HTML comment' => ['<!--<script>alert(1)//-->'];
        yield 'a null byte' => ["<scr\0ipt>alert(1)</script>"];
        yield 'unicode' => ["\u{FF1C}script\u{FF1E} ünïcødé 漢字 🙂"];
        yield 'a template literal' => ['${alert(1)}{{constructor.constructor("alert(1)")()}}'];
    }

    #[DataProvider('payloads')]
    public function testThePayloadStaysText(string $payload): void
    {
        $views = $this->views(['xss' => <<<'PHP'
            <!doctype html><html><head><title><?= $e($text) ?></title></head><body>
            <p id="text"><?= $e($text) ?></p>
            <input id="double" value="<?= $e($text) ?>">
            <input id="single" value='<?= $e($text) ?>'>
            <a id="link" href="/search?q=<?= $e($text) ?>">x</a>
            <textarea id="area"><?= $e($text) ?></textarea>
            <div id="data" data-value='<?= $json($text) ?>'></div>
            <script id="script">window.value = <?= $json($text) ?>;</script>
            </body></html>
            PHP, 'json' => '<?= $json($text) ?>']);

        $document = HTMLDocument::createFromString($views->render('xss', ['text' => $payload])->html, LIBXML_NOERROR);
        $expected = str_replace("\0", "\u{FFFD}", $payload); // the parser replaces NUL, as browsers do

        self::assertCount(1, $document->getElementsByTagName('script'), 'no script was added');
        self::assertSame(['script'], array_map(static fn($e): string => $e->id, iterator_to_array($document->getElementsByTagName('script'))));
        foreach ($document->getElementsByTagName('*') as $element) {
            foreach ($element->attributes as $attribute) {
                self::assertStringStartsNotWith('on', $attribute->name, "no event handler on <{$element->localName}>");
            }
        }
        self::assertCount(0, $document->getElementsByTagName('img'));
        self::assertCount(0, $document->getElementsByTagName('svg'));
        self::assertSame($expected, $document->getElementById('text')?->textContent);
        self::assertSame($expected, $document->getElementById('double')?->getAttribute('value'));
        self::assertSame($expected, $document->getElementById('single')?->getAttribute('value'));
        self::assertSame('/search?q=' . $expected, $document->getElementById('link')?->getAttribute('href'));
        self::assertSame($expected, $document->getElementById('area')?->textContent);
        self::assertSame($payload, json_decode((string) $document->getElementById('data')?->getAttribute('data-value')), 'JSON in an attribute');
        $script = (string) $document->getElementById('script')?->textContent;
        self::assertStringStartsWith('window.value = ', $script);
        self::assertSame($payload, json_decode(substr($script, 15, -1)), 'JSON in a script, whole');
        self::assertDoesNotMatchRegularExpression('/[<>&\'"]/', substr($views->render('json', ['text' => $payload])->html, 1, -1), 'inside the JSON string, no character that could end a script or an attribute');
    }

    /** @return iterable<string, array{string, string}> */
    public static function urls(): iterable
    {
        yield 'javascript' => ['javascript:alert(1)', '#'];
        yield 'mixed case' => ['JaVaScRiPt:alert(1)', '#'];
        yield 'a tab inside' => ["java\tscript:alert(1)", '#'];
        yield 'a newline inside' => ["java\nscript:alert(1)", '#'];
        yield 'leading spaces and controls' => ["  \x01\x0bjavascript:alert(1)", '#'];
        yield 'data' => ['data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==', '#'];
        yield 'vbscript' => ['vbscript:msgbox(1)', '#'];
        yield 'an unknown scheme' => ['custom-app:open', '#'];
        yield 'an entity is only text' => ['&#106;avascript:alert(1)', '&amp;#106;avascript:alert(1)'];
        yield 'https with a query' => ['https://example.test/a?b=1&c="2"', 'https://example.test/a?b=1&amp;c=&quot;2&quot;'];
        yield 'HTTP' => ['HTTP://example.test/', 'HTTP://example.test/'];
        yield 'mailto' => ['mailto:ana@example.test', 'mailto:ana@example.test'];
        yield 'tel' => ['tel:+15550100', 'tel:+15550100'];
        yield 'relative' => ['/notes/1?x=<y>', '/notes/1?x=&lt;y&gt;'];
        yield 'a colon after the path' => ['/a:b', '/a:b'];
        yield 'protocol-relative' => ['//example.test/x', '//example.test/x'];
        yield 'a fragment' => ['#top', '#top'];
    }

    #[DataProvider('urls')]
    public function testOnlySafeLinks(string $url, string $printed): void
    {
        self::assertSame("<a href=\"{$printed}\">", $this->views(['a' => '<a href="<?= $url($link) ?>">'])->render('a', ['link' => $url])->html);
    }

    /** @param array<string, string|null> $views name => source (null: none) */
    private function views(array $views): Views
    {
        foreach ($views as $name => $source) {
            if ($source === null) {
                continue;
            }
            $file = "{$this->folder}/{$name}.php";
            if (!is_dir(\dirname($file))) {
                mkdir(\dirname($file), 0o777, true);
            }
            file_put_contents($file, $source);
        }

        return Views::load($this->folder);
    }

    /** @param \Closure(): mixed $call */
    private function failure(\Closure $call): ViewException
    {
        try {
            $call();
        } catch (ViewException $error) {
            return $error;
        } catch (Throwable $other) {
            self::fail('not a ViewException: ' . $other::class . ': ' . $other->getMessage());
        }
        self::fail('it did not fail');
    }
}
