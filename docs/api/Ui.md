# `Raphp\Ui`

Generated from the code; do not edit by hand ([index](README.md)).

## Application

`final class Raphp\Ui\Application` implements `Raphp\Ui\Tree\WidgetLookup`

A GUI application: the shim, its windows and their screens, wired to the kernel and, optionally, to the worker
supervisor (`docs/protocol/application.md`).

```php
$app = new Application($kernel, $library->start(['backend' => 'window']), $logger, $supervisor);
$app->open(new FilesScreen($client), new Window(title: 'Files'));
exit($app->run());
```

- **Rendering.** A window shows one screen. A change of the screen's state schedules a render of that window at
  the end of the loop turn; however many changes a turn makes, the window renders once. A render's commands go
  to the batcher as one group. A `build()` that throws is logged and the window keeps what it showed.
- **Typed text (P4.6).** A text input's `onChange` runs once typing pauses (`textDebounce`), and on Enter or when
  the input loses the focus. A render's new `text` carries the revision the application was told about, so the
  shim keeps whatever the user typed after it (R15 rule 6) instead of taking the older value.
- **Theme (P4.7).** By default the application follows the desktop's light or dark setting (`appearance.changed`)
  with `lightTheme` and `darkTheme`; `ThemeMode::Light` or `Dark` uses one always. A change sends the shim the
  theme and renders every window again, so screens that read `currentTheme()` follow.
- **Closing.** `window.close_requested` closes the window (its tree, then the window). When the last window has
  closed, the application quits with 0, unless told not to.
- **Shutdown (D47).** The supervisor's shutdown hook is registered before the UI's, and the kernel runs hooks
  last-registered first: the UI goes first (the windows disappear at once), then the workers are stopped in order
  (calls in flight finish, `bye`, and so on).
- **A dead UI (D47).** When the shim fails (`shim.failed`, or a batch it can no longer take), the application
  logs it and stops with the kernel's error code, unless `continueWithoutUi` is set: then it carries on without
  windows (the workers and the rest keep running), and renders are dropped.

Constants:

- `TEXT_DEBOUNCE = 0.3`: Seconds of quiet typing before `onChange` (my number).

### Application::__construct()

```php
public function __construct(
    private readonly Raphp\Core\Kernel $kernel,
    private readonly Raphp\Ui\Ffi\Shim $shim,
    private readonly Psr\Log\LoggerInterface $logger,
    private readonly ?Raphp\Supervisor\Supervisor $supervisor = NULL,
    ?Psr\EventDispatcher\EventDispatcherInterface $events = NULL,
    array $middleware = [],
    private readonly bool $quitWhenLastWindowCloses = true,
    private readonly bool $continueWithoutUi = false,
    float $textDebounce = self::TEXT_DEBOUNCE,
    private Raphp\Ui\Theme\ThemeMode $themeMode = \Raphp\Ui\Theme\ThemeMode::System,
    private readonly Raphp\Ui\Theme\Theme $lightTheme = new \Raphp\Ui\Theme\Theme(),
    ?Raphp\Ui\Theme\Theme $darkTheme = NULL,
)
```

- `@param` list<UiMiddleware> $middleware around every widget handler, outermost first
- `@param` bool $quitWhenLastWindowCloses quit with 0 once no window is left
- `@param` bool $continueWithoutUi keep running when the shim fails, instead of stopping with an error
- `@param` float $textDebounce seconds of quiet typing before a text input's `onChange` runs (FRAMEWORK 8.3); Enter and leaving the input commit at once; 0 commits every change
- `@param` ThemeMode $themeMode follow the desktop's light or dark setting, or always use one of the two themes
- `@param` ?Theme $darkTheme the dark theme; null is `Theme::dark()`

### Application::open()

```php
public function open(Raphp\Ui\Screen\Screen $screen, Raphp\Ui\Window $window = new \Raphp\Ui\Window()): int
```

Opens a window showing a screen and returns the window's id. Before `run()` the window is made when the loop
starts; during it, at the end of the turn.

- `@template` T of object
- `@param` Screen<T> $screen

### Application::close()

```php
public function close(int $window): void
```

Closes a window: its widgets, then the window. Quits when it was the last one, if so configured.

### Application::quit()

```php
public function quit(int $exitCode = \Raphp\Core\Kernel::EXIT_OK): void
```

Asks the application to end with this exit code (the first request decides).

### Application::run()

```php
public function run(?Closure $main = NULL): int
```

Starts the workers (if a supervisor is given) and the UI, runs `$main` (if given) and then waits until a
quit, a signal or a fatal error; runs the shutdown and returns the exit code.

- `@param` (Closure(self): mixed)|null $main

### Application::windows()

```php
public function windows(): array
```

The ids of the open windows.

- `@return` list<int>

### Application::state()

```php
public function state(int $window): ?Raphp\Ui\Screen\ScreenState
```

The state of a window's screen, for code outside its handlers (a worker's progress, a timer).

- `@return` ScreenState<object>|null

### Application::widget()

```php
public function widget(int $id): ?Raphp\Ui\Widget\Widget
```

### Application::currentTheme()

```php
public function currentTheme(): Raphp\Ui\Theme\CurrentTheme
```

The theme the windows are drawn with now, to hand to screens that read its tokens.

### Application::setThemeMode()

```php
public function setThemeMode(Raphp\Ui\Theme\ThemeMode $mode): void
```

Follow the desktop's setting, or always use the light or the dark theme, from now on.

### Application::isUiGone()

```php
public function isUiGone(): bool
```

Whether the UI has ended (closed at shutdown, or failed).

### Application::runningHandlers()

```php
public function runningHandlers(): int
```

How many widget handlers are still running.

## Window

`final readonly class Raphp\Ui\Window`

How a window opens: its title and its size in logical pixels (`shim-commands.md`, `window.create`). The window
system may give it another size; the shim reports the one it got.

Constants:

- `MAX_TITLE_BYTES = 1024`: The shim's limits: a title of at most 1 KiB, sizes from 1 to 100,000.
- `MAX_SIZE = 100000.0`

### Window::__construct()

```php
public function __construct(public string $title = '', public float $width = 800.0, public float $height = 600.0)
```

- `@throws` InvalidWidgetException when the title is too long or not UTF-8, or a size is out of range

## WorkerClient

`final readonly class Raphp\Ui\WorkerClient`

Calls one supervised worker from UI code (FRAMEWORK 8.2): a handler awaits the result, and progress reports
arrive while it waits.

```php
$found = $this->files->call('files.scan', ['path' => $path], onProgress: fn (array $p) => $state->update(progress: $p['done'] / $p['total']));
```

`onProgress` runs on the connection's read loop, so it must be quick: updating the screen's state is (the render
happens later, once per turn). If it throws, the failure is logged and the call goes on.

### WorkerClient::__construct()

```php
public function __construct(private Raphp\Supervisor\Supervisor $supervisor, private string $worker)
```

### WorkerClient::call()

```php
public function call(
    string $method,
    array $params = [],
    ?Closure $onProgress = NULL,
    ?float $timeout = NULL,
    ?Raphp\Async\Cancellation $cancellation = NULL,
): mixed
```

- `@param` array<array-key, mixed> $params
- `@param` (Closure(array<array-key, mixed>): mixed)|null $onProgress called with each progress report's fields
- `@param` float|null $timeout seconds to wait for the answer once a worker has the call; null waits without limit
- `@throws` RpcException when the call fails (the worker's error, a timeout, a crash, no worker ready); cancelling it through `$cancellation` throws `RequestCancelledException` (`E_CANCELLED`), not Amp's `CancelledException`
- `@throws` InvalidArgumentException when the supervisor has no worker of this name

### WorkerClient::worker()

```php
public function worker(): string
```

The worker this client calls.
