<?php

declare(strict_types=1);

namespace Raphp\View\Internal;

use Closure;
use Raphp\View\Html;
use Raphp\View\ViewException;
use Raphp\View\Views;
use Stringable;

/**
 * One rendering of one view (plan P11.5): the helpers it is given, the sections it fills, and the layout it asks for.
 *
 * @internal
 */
final class Scope
{
    /** The helpers' names: a view's data may not use them. */
    public const array HELPERS = ['e', 'raw', 'url', 'json', 'partial', 'layout', 'section', 'end', 'yield'];

    /** The URL schemes `$url()` lets through; anything else becomes `#`. */
    private const array SCHEMES = ['http', 'https', 'mailto', 'tel'];

    /** @var array<string, Html> */
    private array $sections;

    /** @var list<string> sections begun and not ended, the innermost last */
    private array $open = [];

    /** @var array{string, array<string, mixed>}|null */
    private ?array $layout = null;

    /** @param array<string, Html> $sections the sections of the view this one lays out */
    public function __construct(private readonly Views $views, array $sections = [])
    {
        $this->sections = $sections;
    }

    /**
     * @return array{e: Closure(mixed): string, raw: Closure(string): Html, url: Closure(string): string, json: Closure(mixed): string, partial: Closure(string, array<string, mixed>=): Html, layout: Closure(string, array<string, mixed>=): void, section: Closure(string): void, end: Closure(): void, yield: Closure(string, string=): Html}
     */
    public function helpers(): array
    {
        return [
            'e' => self::escape(...),
            'raw' => static fn(string $html): Html => new Html($html),
            'url' => self::url(...),
            'json' => self::json(...),
            'partial' => $this->partial(...),
            'layout' => $this->layout(...),
            'section' => $this->section(...),
            'end' => $this->end(...),
            'yield' => fn(string $name, string $default = ''): Html => $this->sections[$name] ?? new Html(self::escape($default)),
        ];
    }

    /** Text for HTML, in an element or in a quoted attribute; {@see Html} as it is. */
    public static function escape(mixed $value): string
    {
        if ($value instanceof Html) {
            return $value->html;
        }
        if ($value === null) {
            return '';
        }
        if (!\is_scalar($value) && !$value instanceof Stringable) {
            throw new ViewException('$e() prints text: a string, a number or a Stringable, not ' . get_debug_type($value));
        }

        // a NUL becomes U+FFFD, as an HTML parser makes it in an attribute (in text it would drop it)
        return str_replace("\0", "\u{FFFD}", htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'));
    }

    /**
     * A link for `href` or `src`, escaped: a relative one, or one whose scheme is http, https, mailto or tel. Any other
     * (`javascript:`, `data:`, `vbscript:`, however written) becomes `#`.
     */
    public static function url(string $url): string
    {
        $bare = strtolower((string) preg_replace('/[\x00-\x20\x7f]+/', '', $url)); // as browsers read it: no controls, no spaces
        if (preg_match('/\A([a-z][a-z0-9+.\-]*):/', $bare, $match) === 1 && !\in_array($match[1], self::SCHEMES, true)) {
            return '#';
        }

        return self::escape($url);
    }

    /** A value as JSON that is safe inside `<script>` and in a quoted attribute (`<`, `>`, `&`, quotes escaped). */
    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $data */
    public function partial(string $name, array $data = []): Html
    {
        return $this->views->render($name, $data);
    }

    /** @param array<string, mixed> $data */
    public function layout(string $name, array $data = []): void
    {
        $this->layout = [$name, $data];
    }

    public function section(string $name): void
    {
        $this->open[] = $name;
        ob_start();
    }

    public function end(): void
    {
        $name = array_pop($this->open);
        if ($name === null) {
            throw new ViewException('$end() without a $section() to end');
        }
        $this->sections[$name] = new Html((string) ob_get_clean());
    }

    /** @return array{string, array<string, mixed>}|null */
    public function chosenLayout(): ?array
    {
        return $this->layout;
    }

    /** @return array<string, Html> */
    public function sections(): array
    {
        return $this->sections;
    }

    /** @return list<string> */
    public function openSections(): array
    {
        return $this->open;
    }
}
