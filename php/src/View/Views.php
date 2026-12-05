<?php

declare(strict_types=1);

namespace Raphp\View;

use Closure;
use FilesystemIterator;
use InvalidArgumentException;
use Raphp\Http\HttpStatus;
use Raphp\Http\Server\Response;
use Raphp\View\Internal\Compiler;
use Raphp\View\Internal\Scope;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

/**
 * Plain PHP views (plan P11.5): the files of `resources/views/`, read and compiled once when the application starts,
 * so rendering reads no file while a request waits, and a view that does not compile stops the start.
 *
 * ```php
 * return new Response(body: $views->render('notes/list', ['notes' => $notes]));   // resources/views/notes/list.php
 * return $views->response('notes/list', ['notes' => $notes]);                      // the same, as text/html
 * ```
 *
 * A view is HTML with PHP in it, given its data as variables and these helpers:
 *
 * - `<?= $e($text) ?>` prints text escaped for HTML (an element, or a quoted attribute). Print everything through it:
 *   what is already HTML ({@see Html}: `$raw()`, partials, sections) passes unchanged.
 * - `$raw($html)` marks HTML you trust as safe; `$url($link)` is for `href` and `src` (only relative links and http,
 *   https, mailto and tel); `$json($value)` is for `<script>` (and attributes).
 * - `$partial('notes/item', ['note' => $note])` renders another view, as {@see Html}.
 * - `$layout('layouts/app', ['title' => 'Notes'])` renders this view inside a layout, which prints it with
 *   `$yield('content')`. `$section('aside')` ... `$end()` fills a section the layout prints with `$yield('aside')`.
 *
 * A view must not wait (no calls to workers, no I/O): it renders in one go, with output buffering.
 */
final class Views
{
    /** @param array<string, Closure(array<string, mixed>, Scope): void> $views by name */
    private function __construct(private readonly string $directory, private readonly array $views) {}

    /**
     * Reads and compiles every `.php` file under `$directory`; a file's name, without `.php`, is its view's name
     * (`notes/list`).
     *
     * @throws ViewException when the folder is not there or a view does not compile
     */
    public static function load(string $directory): self
    {
        $directory = rtrim($directory, '/\\');
        if (!is_dir($directory)) {
            throw new ViewException("{$directory} is not a folder of views");
        }
        $views = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $name = str_replace('\\', '/', substr($file->getPathname(), \strlen($directory) + 1, -4));
            $path = "{$directory}/{$name}.php"; // as the other messages name it, with / on every system
            $source = file_get_contents($file->getPathname());
            if ($source === false) {
                throw new ViewException("{$path} cannot be read");
            }
            $views[$name] = Compiler::compile($source, $path);
        }
        ksort($views);

        return new self($directory, $views);
    }

    /** @return list<string> the views' names */
    public function names(): array
    {
        return array_keys($this->views);
    }

    public function has(string $name): bool
    {
        return isset($this->views[$name]);
    }

    /**
     * Renders a view, inside its layout if it asks for one.
     *
     * @param array<string, mixed> $data the view's variables, by name
     *
     * @throws ViewException when the view is not there, or it (or its layout, or a partial) fails
     * @throws InvalidArgumentException when a name of `$data` is not a variable's, or is a helper's
     */
    public function render(string $name, array $data = []): Html
    {
        foreach (array_keys($data) as $key) {
            if (preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $key) !== 1 || \in_array($key, Scope::HELPERS, true) || $key === 'this' || str_starts_with($key, '__')) {
                throw new InvalidArgumentException("\"{$key}\" cannot be a view's variable: it is not a name, or it is a helper's (" . implode(', ', Scope::HELPERS) . ')');
            }
        }
        $html = '';
        $sections = [];
        for ($depth = 0; ; $depth++) {
            if ($depth > 16) {
                throw new ViewException("the layouts of {$name} nest more than 16 deep: does a layout ask for itself?");
            }
            $scope = new Scope($this, $sections);
            $html = $this->run($name, $data, $scope);
            $layout = $scope->chosenLayout();
            if ($layout === null) {
                return new Html($html);
            }
            $sections = [...$scope->sections(), 'content' => new Html($html)]; // this rendering is the next one's content
            [$name, $layoutData] = $layout;
            $data = [...$data, ...$layoutData];
        }
    }

    /**
     * {@see self::render()} as a `text/html` response.
     *
     * @param array<string, mixed> $data
     */
    public function response(string $name, array $data = [], int $status = HttpStatus::OK): Response
    {
        return new Response($status, ['content-type' => 'text/html; charset=utf-8'], $this->render($name, $data)->html);
    }

    /** @param array<string, mixed> $data */
    private function run(string $name, array $data, Scope $scope): string
    {
        $view = $this->views[$name] ?? null;
        if ($view === null) {
            throw new ViewException("there is no view {$name} ({$this->directory}/{$name}.php)");
        }
        $level = ob_get_level();
        ob_start();
        try {
            $view($data, $scope);
            $open = $scope->openSections();
            if ($open !== []) {
                throw new ViewException("{$this->directory}/{$name}.php: \$section('" . end($open) . "') has no \$end()");
            }

            return (string) ob_get_clean();
        } catch (ViewException $error) {
            self::close($level);

            throw $error;
        } catch (Throwable $error) {
            self::close($level);

            throw new ViewException("{$this->directory}/{$name}.php:" . self::line($error) . ': ' . $error::class . ': ' . $error->getMessage(), 0, $error);
        }
    }

    private static function close(int $level): void
    {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
    }

    /** The line of the view where it failed: in the view's own code, or where the view called what failed. */
    private static function line(Throwable $error): int
    {
        if (str_contains($error->getFile(), "eval()'d code")) {
            return $error->getLine();
        }
        foreach ($error->getTrace() as $frame) {
            if (str_contains($frame['file'] ?? '', "eval()'d code")) {
                return $frame['line'] ?? 0;
            }
        }

        return 0;
    }
}
