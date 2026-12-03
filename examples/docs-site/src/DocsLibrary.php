<?php

declare(strict_types=1);

namespace Raphp\Examples\DocsSite;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Extension\HeadingPermalink\HeadingPermalink;
use League\CommonMark\Extension\HeadingPermalink\HeadingPermalinkExtension;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\StringContainerHelper;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\HtmlRenderer;
use RuntimeException;

/**
 * The documentation as a set of pages: which Markdown files are in the site, their addresses, and each page rendered
 * to HTML with its links pointing at other pages of the site. Runs in the worker: it reads files and renders with
 * plain blocking calls, which is what a worker is for.
 *
 * A page's address is its path under the docs folder with `.html` for `.md`, and `index.html` for a `README.md`:
 * `guide/runtime.md` is `guide/runtime.html`. Links between pages are relative, so the same HTML works served live
 * and exported to a folder.
 */
final class DocsLibrary
{
    /** @var array<string, array{mtime: int, html: string, title: string, text: string, headings: list<array{string, string}>}> by address */
    private array $rendered = [];

    /** The file that says what the site shows, in order: `site.json` in the docs folder. */
    public const string MANIFEST = 'site.json';

    /** @var array<string, array{source: string, section: string, label: string}>|null by address, in site order */
    private ?array $pages = null;

    private int $manifestTime = -1;

    private readonly MarkdownParser $parser;

    private readonly HtmlRenderer $renderer;

    public function __construct(private readonly string $root)
    {
        $environment = new Environment([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'heading_permalink' => ['id_prefix' => '', 'fragment_prefix' => '', 'symbol' => '#', 'insert' => 'after', 'title' => 'Link to this section'],
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new GithubFlavoredMarkdownExtension());
        $environment->addExtension(new HeadingPermalinkExtension());
        $this->parser = new MarkdownParser($environment);
        $this->renderer = new HtmlRenderer($environment);
    }

    /**
     * Every page of the site, in order, as `site.json` lists them: sections, each with its pages (`[file, label]`) and
     * optionally folders whose other `.md` files follow (README first, labelled by their first heading). A listed file
     * that does not exist is left out. Read again when `site.json` changes.
     *
     * @return array<string, array{source: string, section: string, label: string}> by address
     *
     * @throws RuntimeException when `site.json` is missing or not as described
     */
    public function pages(): array
    {
        $manifest = "{$this->root}/" . self::MANIFEST;
        clearstatcache(true, $manifest);
        $mtime = (int) @filemtime($manifest);
        if ($this->pages !== null && $mtime === $this->manifestTime) {
            return $this->pages;
        }
        $json = @file_get_contents($manifest);
        $site = is_string($json) ? json_decode($json, true, 16) : null;
        if (!is_array($site) || !is_array($site['sections'] ?? null)) {
            throw new RuntimeException(self::MANIFEST . ' is missing or is not {"sections": [...]}');
        }
        $pages = [];
        foreach ($site['sections'] as $section) {
            $title = is_array($section) ? ($section['title'] ?? null) : null;
            $listed = is_array($section) ? ($section['pages'] ?? []) : null;
            $folders = is_array($section) ? ($section['folders'] ?? []) : null;
            if (!is_string($title) || !is_array($listed) || !is_array($folders)) {
                throw new RuntimeException(self::MANIFEST . ': a section is {"title": "...", "pages": [[file, label], ...], "folders": [...]}');
            }
            foreach ($listed as $entry) {
                if (!is_array($entry) || !is_string($entry[0] ?? null) || !is_string($entry[1] ?? null) || !str_ends_with($entry[0], '.md')) {
                    throw new RuntimeException(self::MANIFEST . ": a page in \"{$title}\" is [\"file.md\", \"label\"]");
                }
                if (is_file("{$this->root}/{$entry[0]}")) {
                    $pages[self::address($entry[0])] ??= ['source' => $entry[0], 'section' => $title, 'label' => $entry[1]];
                }
            }
            foreach ($folders as $folder) {
                foreach (is_string($folder) ? $this->folder($folder) : [] as $file) {
                    $pages[self::address($file)] ??= ['source' => $file, 'section' => $title, 'label' => $this->heading($file)];
                }
            }
        }
        $this->manifestTime = $mtime;

        return $this->pages = $pages;
    }

    /** The home page: the first page of the site. */
    public function home(): string
    {
        $first = array_key_first($this->pages());

        return $first ?? throw new RuntimeException(self::MANIFEST . ' lists no page that exists');
    }

    /**
     * One page: its title, its section and its body as HTML (without the surrounding layout).
     *
     * @return array{title: string, section: string, html: string, headings: list<array{string, string}>}
     *
     * @throws PageNotFoundException when the site has no such page
     */
    public function page(string $address): array
    {
        $page = $this->pages()[$address] ?? throw new PageNotFoundException("no page {$address}");
        $rendered = $this->render($address, $page['source']);

        return ['title' => $rendered['title'], 'section' => $page['section'], 'html' => $rendered['html'], 'headings' => $rendered['headings']];
    }

    /**
     * What the search looks through: every page's address, title, section, headings and plain text.
     *
     * @return list<array{url: string, title: string, section: string, headings: list<array{string, string}>, text: string}>
     */
    public function index(): array
    {
        $entries = [];
        foreach ($this->pages() as $address => $page) {
            $rendered = $this->render($address, $page['source']);
            $entries[] = [
                'url' => $address,
                'title' => $rendered['title'],
                'section' => $page['section'],
                'headings' => $rendered['headings'],
                'text' => $rendered['text'],
            ];
        }

        return $entries;
    }

    /** The address of a docs file: `guide/README.md` is `guide/index.html`, `api/Rpc.md` is `api/Rpc.html`. */
    public static function address(string $file): string
    {
        $base = substr($file, 0, -3);

        return (basename($base) === 'README' ? substr($base, 0, -6) . 'index' : $base) . '.html';
    }

    /** The relative URL from one page to another address: from `guide/ui.html`, `api/Rpc.html` is `../api/Rpc.html`. */
    public static function relative(string $from, string $to): string
    {
        $depth = substr_count($from, '/');

        return str_repeat('../', $depth) . $to;
    }

    /** @return array{mtime: int, html: string, title: string, text: string, headings: list<array{string, string}>} */
    private function render(string $address, string $source): array
    {
        $path = "{$this->root}/{$source}";
        clearstatcache(true, $path); // a long-running worker: an edit made meanwhile must show
        $mtime = (int) @filemtime($path);
        $cached = $this->rendered[$address] ?? null;
        if ($cached !== null && $cached['mtime'] === $mtime) {
            return $cached;
        }
        $markdown = @file_get_contents($path);
        if ($markdown === false) {
            throw new RuntimeException("{$source} cannot be read");
        }

        $document = $this->parser->parse($markdown);
        $this->rewriteLinks($document, $address, dirname($source));
        $title = null;
        $headings = [];
        foreach ($document->iterator() as $node) {
            if (!$node instanceof Heading) {
                continue;
            }
            $text = trim(StringContainerHelper::getChildText($node));
            if ($node->getLevel() === 1 && $title === null) {
                $title = $text;
            } elseif ($node->getLevel() <= 3) {
                $slug = null;
                foreach ($node->children() as $child) {
                    if ($child instanceof HeadingPermalink) {
                        $slug = $child->getSlug();
                    }
                }
                $headings[] = [$text, $slug === null ? $address : "{$address}#{$slug}"];
            }
        }
        $text = preg_replace('/\s+/', ' ', StringContainerHelper::getChildText($document)) ?? '';

        return $this->rendered[$address] = [
            'mtime' => $mtime,
            'html' => (string) $this->renderer->renderDocument($document),
            'title' => $title ?? basename($source, '.md'),
            'text' => trim($text),
            'headings' => $headings,
        ];
    }

    /**
     * Points links to other docs at their pages, keeps links to the web, and turns links to anything else (a source
     * file, an example folder: not part of the site) into plain text.
     */
    private function rewriteLinks(Document $document, string $address, string $folder): void
    {
        $links = [];
        foreach ($document->iterator() as $node) {
            if ($node instanceof Link) {
                $links[] = $node;
            }
        }
        foreach ($links as $link) {
            $url = $link->getUrl();
            if ($url === '' || $url[0] === '#' || preg_match('#\A[a-z][a-z0-9+.-]*:#i', $url) === 1) {
                continue;
            }
            [$path, $fragment] = array_pad(explode('#', $url, 2), 2, null);
            $target = self::normalize(($folder === '.' ? '' : "{$folder}/") . $path);
            if ($target !== null && ($target === '' || str_ends_with($target, '/'))) {
                $target .= 'README.md';
            }
            $known = $target !== null && str_ends_with($target, '.md') && isset($this->pages()[self::address($target)]);
            if ($known) {
                $link->setUrl(self::relative($address, self::address($target)) . ($fragment !== null ? "#{$fragment}" : ''));

                continue;
            }
            self::unwrap($link);
        }
    }

    /** `guide/../api/./Rpc.md` is `api/Rpc.md`; a path that leaves the docs folder is null. */
    private static function normalize(string $path): ?string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);
            } elseif ($part !== '.' && $part !== '') {
                $parts[] = $part;
            }
        }

        return implode('/', $parts) . (str_ends_with($path, '/') && $parts !== [] ? '/' : '');
    }

    private static function unwrap(Link $link): void
    {
        $children = [];
        foreach ($link->children() as $child) {
            $children[] = $child;
        }
        foreach ($children as $child) {
            $link->insertBefore($child);
        }
        if ($children === []) {
            $link->insertBefore(new Text($link->getUrl()));
        }
        $link->detach();
    }

    /** A file's first heading, as plain text without the `Raphp\` namespace prefix; its name if it has none. */
    private function heading(string $file): string
    {
        $handle = @fopen("{$this->root}/{$file}", 'r');
        $line = $handle === false ? false : fgets($handle);
        if ($handle !== false) {
            fclose($handle);
        }
        if (!is_string($line) || !str_starts_with($line, '# ')) {
            return basename($file, '.md');
        }
        $text = trim(str_replace('`', '', substr($line, 2)));

        return str_starts_with($text, 'Raphp\\') ? substr($text, 6) : $text;
    }

    /** @return list<string> the `.md` files of a folder, README first, the rest by name */
    private function folder(string $folder): array
    {
        $names = @scandir("{$this->root}/{$folder}");
        $files = [];
        foreach ($names === false ? [] : $names as $name) {
            if (str_ends_with($name, '.md') && $name !== 'README.md') {
                $files[] = "{$folder}/{$name}";
            }
        }
        sort($files);
        if (is_file("{$this->root}/{$folder}/README.md")) {
            array_unshift($files, "{$folder}/README.md");
        }

        return $files;
    }
}
