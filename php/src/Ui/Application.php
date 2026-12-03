<?php

declare(strict_types=1);

namespace Raphp\Ui;

use Closure;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Raphp\Core\Kernel;
use Raphp\Supervisor\Supervisor;
use Raphp\Ui\Batch\CommandBatcher;
use Raphp\Ui\Event\UiEventDispatcher;
use Raphp\Ui\Event\UiMiddleware;
use Raphp\Ui\Ffi\Shim;
use Raphp\Ui\Ffi\ShimEvent;
use Raphp\Ui\Ffi\ShimException;
use Raphp\Ui\Screen\Screen;
use Raphp\Ui\Screen\ScreenState;
use Raphp\Ui\Theme\ColorScheme;
use Raphp\Ui\Theme\CurrentTheme;
use Raphp\Ui\Theme\Theme;
use Raphp\Ui\Theme\ThemeMode;
use Raphp\Ui\Tree\TextRevisions;
use Raphp\Ui\Tree\VirtualTree;
use Raphp\Ui\Tree\WidgetIds;
use Raphp\Ui\Tree\WidgetLookup;
use Raphp\Ui\Widget\Widget;
use Revolt\EventLoop;
use Throwable;

/**
 * A GUI application: the shim, its windows and their screens, wired to the kernel and, optionally, to the worker
 * supervisor (`docs/protocol/application.md`).
 *
 * ```php
 * $app = new Application($kernel, $library->start(['backend' => 'window']), $logger, $supervisor);
 * $app->open(new FilesScreen($client), new Window(title: 'Files'));
 * exit($app->run());
 * ```
 *
 * - **Rendering.** A window shows one screen. A change of the screen's state schedules a render of that window at
 *   the end of the loop turn; however many changes a turn makes, the window renders once. A render's commands go
 *   to the batcher as one group. A `build()` that throws is logged and the window keeps what it showed.
 * - **Typed text (P4.6).** A text input's `onChange` runs once typing pauses (`textDebounce`), and on Enter or when
 *   the input loses the focus. A render's new `text` carries the revision the application was told about, so the
 *   shim keeps whatever the user typed after it (R15 rule 6) instead of taking the older value.
 * - **Theme (P4.7).** By default the application follows the desktop's light or dark setting (`appearance.changed`)
 *   with `lightTheme` and `darkTheme`; `ThemeMode::Light` or `Dark` uses one always. A change sends the shim the
 *   theme and renders every window again, so screens that read `currentTheme()` follow.
 * - **Closing.** `window.close_requested` closes the window (its tree, then the window). When the last window has
 *   closed, the application quits with 0, unless told not to.
 * - **Shutdown (D47).** The supervisor's shutdown hook is registered before the UI's, and the kernel runs hooks
 *   last-registered first: the UI goes first (the windows disappear at once), then the workers are stopped in order
 *   (calls in flight finish, `bye`, and so on).
 * - **A dead UI (D47).** When the shim fails (`shim.failed`, or a batch it can no longer take), the application
 *   logs it and stops with the kernel's error code, unless `continueWithoutUi` is set: then it carries on without
 *   windows (the workers and the rest keep running), and renders are dropped.
 */
final class Application implements WidgetLookup
{
    /** Seconds of quiet typing before `onChange` (my number). */
    public const float TEXT_DEBOUNCE = 0.3;

    private readonly WidgetIds $widgetIds;

    private readonly TextRevisions $revisions;

    private readonly Theme $darkTheme;

    private readonly CurrentTheme $currentTheme;

    /** What the desktop last said it prefers; light until it says. */
    private ColorScheme $systemScheme = ColorScheme::Light;

    private readonly CommandBatcher $batcher;

    private readonly UiEventDispatcher $dispatcher;

    /** @var array<int, array{screen: Screen<object>, state: ScreenState<object>, tree: VirtualTree}> */
    private array $windows = [];

    /** @var int<0, max> */
    private int $lastWindow = 0;

    /** @var array<int, true> windows to render at the end of this turn */
    private array $dirty = [];

    private ?string $renderScheduled = null;

    private bool $uiGone = false;

    /**
     * @param list<UiMiddleware> $middleware around every widget handler, outermost first
     * @param bool $quitWhenLastWindowCloses quit with 0 once no window is left
     * @param bool $continueWithoutUi keep running when the shim fails, instead of stopping with an error
     * @param float $textDebounce seconds of quiet typing before a text input's `onChange` runs (FRAMEWORK 8.3);
     *                            Enter and leaving the input commit at once; 0 commits every change
     * @param ThemeMode $themeMode follow the desktop's light or dark setting, or always use one of the two themes
     * @param ?Theme $darkTheme the dark theme; null is `Theme::dark()`
     */
    public function __construct(
        private readonly Kernel $kernel,
        private readonly Shim $shim,
        private readonly LoggerInterface $logger,
        private readonly ?Supervisor $supervisor = null,
        ?EventDispatcherInterface $events = null,
        array $middleware = [],
        private readonly bool $quitWhenLastWindowCloses = true,
        private readonly bool $continueWithoutUi = false,
        float $textDebounce = self::TEXT_DEBOUNCE,
        private ThemeMode $themeMode = ThemeMode::System,
        private readonly Theme $lightTheme = new Theme(),
        ?Theme $darkTheme = null,
    ) {
        $this->darkTheme = $darkTheme ?? Theme::dark();
        $this->currentTheme = new CurrentTheme($this->themeFor($this->themeMode, ColorScheme::Light));
        $this->widgetIds = new WidgetIds();
        $this->revisions = new TextRevisions();
        $this->batcher = new CommandBatcher($shim, onFailure: $this->uiFailed(...));
        $this->dispatcher = new UiEventDispatcher($this, $logger, $events, $middleware, $this->batcher, $this->revisions, $textDebounce);
        $this->send([$this->currentTheme->get()->toCommand()], 'theme');
    }

    /**
     * Opens a window showing a screen and returns the window's id. Before `run()` the window is made when the loop
     * starts; during it, at the end of the turn.
     *
     * @template T of object
     *
     * @param Screen<T> $screen
     */
    public function open(Screen $screen, Window $window = new Window()): int
    {
        $id = ++$this->lastWindow;
        $state = new ScreenState($screen->initialState(), function () use ($id): void {
            $this->invalidate($id);
        });
        $this->windows[$id] = ['screen' => $screen, 'state' => $state, 'tree' => new VirtualTree($id, $this->widgetIds, $this->revisions)];

        $this->send([['op' => 'window.create', 'id' => $id, 'title' => $window->title, 'width' => $window->width, 'height' => $window->height]], "open window {$id}");
        $this->render($id);

        return $id;
    }

    /** Closes a window: its widgets, then the window. Quits when it was the last one, if so configured. */
    public function close(int $window): void
    {
        $entry = $this->windows[$window] ?? null;
        if ($entry === null) {
            return;
        }
        unset($this->windows[$window], $this->dirty[$window]);
        $this->send([...$entry['tree']->clear(), ['op' => 'window.destroy', 'id' => $window]], "close window {$window}");

        if ($this->windows === [] && $this->quitWhenLastWindowCloses) {
            $this->quit();
        }
    }

    /** Asks the application to end with this exit code (the first request decides). */
    public function quit(int $exitCode = Kernel::EXIT_OK): void
    {
        $this->kernel->stop($exitCode);
    }

    /**
     * Starts the workers (if a supervisor is given) and the UI, runs `$main` (if given) and then waits until a
     * quit, a signal or a fatal error; runs the shutdown and returns the exit code.
     *
     * @param (Closure(self): mixed)|null $main
     */
    public function run(?Closure $main = null): int
    {
        if ($this->supervisor !== null) {
            $supervisor = $this->supervisor;
            $this->kernel->onShutdown(static fn() => $supervisor->stop(), 'workers');
        }
        // Registered last, so run first (D47).
        $this->kernel->onShutdown($this->closeUi(...), 'ui');

        return $this->kernel->run(function (Kernel $kernel) use ($main): void {
            $this->shim->listen($this->onShimEvent(...));
            $this->supervisor?->start();
            if ($main !== null) {
                $main($this);
            }
            $kernel->awaitStop();
        });
    }

    /**
     * The ids of the open windows.
     *
     * @return list<int>
     */
    public function windows(): array
    {
        return array_keys($this->windows);
    }

    /**
     * The state of a window's screen, for code outside its handlers (a worker's progress, a timer).
     *
     * @return ScreenState<object>|null
     */
    public function state(int $window): ?ScreenState
    {
        return ($this->windows[$window] ?? null)['state'] ?? null;
    }

    public function widget(int $id): ?Widget
    {
        foreach ($this->windows as $entry) {
            $widget = $entry['tree']->widget($id);
            if ($widget !== null) {
                return $widget;
            }
        }

        return null;
    }

    /** The theme the windows are drawn with now, to hand to screens that read its tokens. */
    public function currentTheme(): CurrentTheme
    {
        return $this->currentTheme;
    }

    /** Follow the desktop's setting, or always use the light or the dark theme, from now on. */
    public function setThemeMode(ThemeMode $mode): void
    {
        $this->themeMode = $mode;
        $this->useTheme($this->themeFor($mode, $this->systemScheme));
    }

    /** Whether the UI has ended (closed at shutdown, or failed). */
    public function isUiGone(): bool
    {
        return $this->uiGone;
    }

    /** How many widget handlers are still running. */
    public function runningHandlers(): int
    {
        return $this->dispatcher->running();
    }

    /**
     * Every shim event comes here first. Public for tests that hand it an event the headless shim cannot make.
     *
     * @internal
     */
    public function onShimEvent(ShimEvent $event): void
    {
        if ($event->type === 'window.close_requested' && is_int($event->fields['window'] ?? null)) {
            $this->close($event->fields['window']);
        } elseif ($event->type === 'appearance.changed') {
            $this->systemScheme = ($event->fields['color_scheme'] ?? null) === 'dark' ? ColorScheme::Dark : ColorScheme::Light;
            $this->useTheme($this->themeFor($this->themeMode, $this->systemScheme));
        } elseif ($event->type === 'shim.failed') {
            $reason = $event->fields['reason'] ?? null;
            $this->uiFailed(new ShimException('the shim failed: ' . (is_string($reason) ? $reason : 'no reason given')));
        }

        $this->dispatcher->dispatch($event);
    }

    private function themeFor(ThemeMode $mode, ColorScheme $system): Theme
    {
        $scheme = match ($mode) {
            ThemeMode::Light => ColorScheme::Light,
            ThemeMode::Dark => ColorScheme::Dark,
            ThemeMode::System => $system,
        };

        return $scheme === ColorScheme::Dark ? $this->darkTheme : $this->lightTheme;
    }

    /** Draws everything with `$theme` from now on: the shim's colors and font, then every window rendered again. */
    private function useTheme(Theme $theme): void
    {
        if ($theme === $this->currentTheme->get()) {
            return;
        }
        $this->currentTheme->set($theme);
        $this->send([$theme->toCommand()], 'theme');
        foreach (array_keys($this->windows) as $window) {
            $this->invalidate($window);
        }
    }

    private function invalidate(int $window): void
    {
        // A window that has closed, or a UI that is gone, is skipped by render() itself.
        $this->dirty[$window] = true;
        $this->renderScheduled ??= EventLoop::defer(function (): void {
            $this->renderScheduled = null;
            $dirty = array_keys($this->dirty);
            $this->dirty = [];
            foreach ($dirty as $window) {
                $this->render($window);
            }
        });
    }

    private function render(int $window): void
    {
        $entry = $this->windows[$window] ?? null;
        if ($entry === null || $this->uiGone) {
            return;
        }

        try {
            $root = $entry['screen']->build($entry['state']);
        } catch (Throwable $error) {
            $this->logger->error('a screen failed to build; the window keeps what it showed', ['window' => $window, 'screen' => $entry['screen']::class, 'exception' => $error]);

            return;
        }

        $this->send($entry['tree']->render($root), "window {$window} render");
    }

    /**
     * @param list<array<string, mixed>> $commands
     */
    private function send(array $commands, string $origin): void
    {
        if ($this->uiGone) {
            return;
        }
        $this->batcher->queue($commands, $origin);
    }

    private function uiFailed(ShimException $failure): void
    {
        if ($this->uiGone) {
            return;
        }
        $this->uiGone = true;
        $this->windows = [];
        $this->dirty = [];

        if ($this->continueWithoutUi) {
            $this->logger->error('the UI has failed; carrying on without it, as configured', ['exception' => $failure]);

            return;
        }
        $this->logger->error('the UI has failed; stopping', ['exception' => $failure]);
        $this->kernel->stop(Kernel::EXIT_ERROR);
    }

    /** The UI's shutdown hook: sends what is pending, then closes the shim, which takes the windows away. */
    private function closeUi(): void
    {
        if (!$this->uiGone) {
            try {
                $this->batcher->flush();
            } catch (ShimException $failure) {
                $this->logger->debug('the last commands could not be sent at shutdown', ['exception' => $failure]);
            }
        }
        $this->uiGone = true;
        $this->windows = [];
        $this->dirty = [];
        $this->shim->close();
        $this->logger->info('the UI is closed');
    }
}
