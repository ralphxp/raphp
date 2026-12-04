<?php

declare(strict_types=1);

namespace Raphp\Examples\DocsSite;

use Raphp\Http\Client\Request;
use Raphp\Http\Client\Response;
use Raphp\Http\HttpClient;
use Throwable;

/**
 * `--self-check`: the site calls itself over loopback, with Raphp's HTTP client, and reports what it found: the home
 * redirect, every page in the search index, every link on every page, the assets, and addresses that must not be
 * found.
 */
final class SelfCheck
{
    /** @var array<string, array{ok: bool, detail: string}> */
    private array $checks = [];

    private readonly HttpClient $client;

    public function __construct(private readonly string $base)
    {
        $this->client = new HttpClient();
    }

    /** @return array{passed: bool, checks: array<string, array{ok: bool, detail: string}>} */
    public function run(): array
    {
        $this->check('home goes to the first page', function (): array {
            $r = $this->get('/');
            $body = $r->getBody()->buffer();
            $landed = $r->getRequest()->getUri()->getPath();

            return [$r->getStatus() === 200 && str_contains($body, '<title>') && $landed !== '/', "{$r->getStatus()} at {$landed}, " . strlen($body) . ' bytes'];
        });

        $pages = [];
        $this->check('the search index', function () use (&$pages): array {
            $r = $this->get('/search-index.js');
            $body = $r->getBody()->buffer();
            $json = json_decode((string) preg_replace('/\A[^=]*= |;\s*\z/', '', $body), true);
            foreach (is_array($json) ? $json : [] as $entry) {
                if (is_array($entry) && is_string($entry['url'] ?? null)) {
                    $pages[] = $entry['url'];
                }
            }

            return [$r->getStatus() === 200 && count($pages) > 10, count($pages) . ' pages'];
        });

        $this->check('every page, and every link on it', function () use ($pages): array {
            $known = array_flip([...$pages, 'assets/style.css', 'assets/search.js']);
            $broken = [];
            $links = 0;
            foreach ($pages as $page) {
                $r = $this->get('/' . $page);
                $body = $r->getBody()->buffer();
                if ($r->getStatus() !== 200) {
                    $broken[] = "{$page}: {$r->getStatus()}";

                    continue;
                }
                preg_match_all('/(?:href|src)="([^"#]*)(?:#[^"]*)?"/', $body, $found);
                foreach ($found[1] as $href) {
                    if ($href === '' || preg_match('#\A[a-z]+:#', $href) === 1) {
                        continue;
                    }
                    ++$links;
                    $target = self::resolve($page, html_entity_decode($href));
                    if (!isset($known[$target])) {
                        $broken[] = "{$page}: {$href}";
                    }
                }
            }

            return [$pages !== [] && $broken === [], $broken === [] ? count($pages) . " pages, {$links} links" : implode(', ', array_slice($broken, 0, 5))];
        });

        $this->check('the assets', function (): array {
            $css = $this->get('/assets/style.css');
            $js = $this->get('/assets/search.js');
            $css->getBody()->buffer();
            $js->getBody()->buffer();

            return [
                $css->getStatus() === 200 && str_starts_with((string) $css->getHeader('content-type'), 'text/css')
                    && $js->getStatus() === 200 && str_starts_with((string) $js->getHeader('content-type'), 'text/javascript'),
                "{$css->getStatus()}, {$js->getStatus()}",
            ];
        });

        $this->check('what is not a page is not found', function (): array {
            $statuses = [];
            foreach (['/guide/nope.html', '/PROGRESS.html', '/guide/..%2F..%2Fcomposer.json', '/x/y/z', '/assets/nope.css'] as $path) {
                $r = $this->get($path);
                $r->getBody()->buffer();
                $statuses[] = $r->getStatus();
            }

            return [array_unique($statuses) === [404], implode(' ', $statuses)];
        });

        $passed = $this->checks !== [] && !in_array(false, array_column($this->checks, 'ok'), true);

        return ['passed' => $passed, 'checks' => $this->checks];
    }

    /** `../api/Rpc.html` from `guide/ui.html` is `api/Rpc.html`. */
    private static function resolve(string $from, string $href): string
    {
        $parts = explode('/', dirname($from) === '.' ? '' : dirname($from));
        foreach (explode('/', $href) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '.') {
                $parts[] = $part;
            }
        }

        return implode('/', array_filter($parts, static fn(string $p): bool => $p !== ''));
    }

    /** @param \Closure(): array{bool, string} $check */
    private function check(string $name, \Closure $check): void
    {
        try {
            [$ok, $detail] = $check();
        } catch (Throwable $error) {
            [$ok, $detail] = [false, $error::class . ': ' . $error->getMessage()];
        }
        $this->checks[$name] = ['ok' => $ok, 'detail' => $detail];
    }

    private function get(string $path): Response
    {
        return $this->client->request(new Request($this->base . $path));
    }
}
