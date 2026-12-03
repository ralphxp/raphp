<?php

declare(strict_types=1);

namespace Raphp\Examples\DocsSite;

/**
 * The HTML around a page: the site's name, the search box, the list of pages by section (the page's own section
 * open), the page's contents, and a list of its sections. Every address is relative, so a page works served and
 * exported alike.
 */
final readonly class Layout
{
    /**
     * @param array{title: string, section: string, html: string, headings: list<array{string, string}>} $page
     * @param array<string, array{source: string, section: string, label: string}> $pages every page, in order
     */
    public function page(string $address, array $page, array $pages): string
    {
        $up = DocsLibrary::relative($address, '');
        $home = self::e((string) array_key_first($pages));
        $title = self::e($page['title']);
        $nav = '';
        $bySection = [];
        foreach ($pages as $to => $about) {
            $bySection[$about['section']][] = $to;
        }
        foreach ($bySection as $section => $addresses) {
            $open = $section === $page['section'] ? ' open' : '';
            $nav .= '<details' . $open . '><summary>' . self::e($section) . "</summary><ul>\n";
            foreach ($addresses as $to) {
                $current = $to === $address ? ' aria-current="page"' : '';
                $label = $pages[$to]['label'];
                $nav .= '<li><a href="' . self::e(DocsLibrary::relative($address, $to)) . '"' . $current . '>' . self::e($label) . "</a></li>\n";
            }
            $nav .= "</ul></details>\n";
        }
        $toc = '';
        foreach ($page['headings'] as [$text, $target]) {
            $fragment = strstr($target, '#');
            if ($fragment !== false) {
                $toc .= '<li><a href="' . self::e($fragment) . '">' . self::e($text) . "</a></li>\n";
            }
        }
        $toc = $toc === '' ? '' : "<nav class=\"toc\" aria-label=\"On this page\"><p>On this page</p><ul>\n{$toc}</ul></nav>";

        return <<<HTML
            <!doctype html>
            <html lang="en">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>{$title} · Raphp</title>
            <link rel="stylesheet" href="{$up}assets/style.css">
            <script src="{$up}assets/search.js" defer></script>
            </head>
            <body data-root="{$up}">
            <header>
            <a class="brand" href="{$up}{$home}">Raphp</a>
            <form class="search" role="search">
            <input type="search" id="search" placeholder="Search the docs" aria-label="Search the docs" autocomplete="off">
            <ol id="results" hidden></ol>
            </form>
            </header>
            <div class="layout">
            <nav class="pages" aria-label="Pages">
            {$nav}</nav>
            <main>
            {$page['html']}
            </main>
            {$toc}
            </div>
            </body>
            </html>

            HTML;
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
