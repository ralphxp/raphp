# Windows and Screens

A Raphp desktop application opens native windows from PHP. You describe what a window shows with a **screen**, and
the framework draws it through a small native library, the **shim**, loaded with PHP's FFI.

## Introduction

The master process owns the windows. It runs your screens and their handlers, so it must never do slow work: a
handler that computes for a second freezes the window for a second. Slow work goes to [workers](workers.md), which
the window calls by name ([Handling Events](ui-events.md#calling-a-worker)). You never draw: a screen returns
widgets for a state, and the framework sends the shim only what changed since the last time.

The example `examples/hello-gui` is a complete application (a folder scanner with a worker). Run it with
`make shim && php examples/hello-gui/main.php --slow`.

## Assembling an application

An application needs four things: a logger, a [kernel](lifecycle.md), a started shim and, if you have workers, a
supervisor. This is a whole program, a counter with one button. Save it as `apps/counter/main.php`; the screen and
its state, below, go in `apps/counter/src/`.

```php
<?php // main.php

declare(strict_types=1);

use App\CounterScreen;
use Raphp\Core\Kernel;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Ui\Application;
use Raphp\Ui\Ffi\Loader;
use Raphp\Ui\Window;

use function Raphp\Async\delay;

require __DIR__ . '/../../vendor/autoload.php';

$headless = in_array('--headless', $argv, true); // no window: for a quick check or a test
$logger = (new LoggerFactory())->create(LogLevel::Info, channel: 'master');

$library = (new Loader($logger))->load(
    __DIR__ . '/../../shim/target/release/libraphp.so',
    __DIR__ . '/../../shim/include/raphp.h',
);
$shim = $library->start($headless ? [] : ['backend' => 'window']);

$app = new Application(new Kernel($logger), $shim, $logger);
$window = $app->open(new CounterScreen(), new Window(title: 'Counter', width: 320, height: 160));

exit($app->run(static function (Application $app) use ($headless, $window, $logger): void {
    if ($headless) {
        delay(0.1); // the first render reaches the shim
        $logger->info('headless: count is ' . $app->state($window)?->get()->count);
        $app->quit(); // there is no window for the user to close
    }
}));
```

The `App\` namespace must be mapped to `apps/counter/src/` in the repository's `composer.json`, followed by
`composer dump-autoload`. [Directory Structure](structure.md#classes-src) shows the lines to add.

Run it from the repository root. `php apps/counter/main.php` opens the window; the program ends with exit code 0
when you close it. With `--headless` it starts the shim without a window, logs the state, and ends by calling
`$app->quit()`:

```
$ php apps/counter/main.php --headless
[2026-12-02T18:26:59.689+00:00] master.INFO: headless: count is 0
[2026-12-02T18:26:59.691+00:00] master.INFO: the UI is closed
$ echo $?
0
```

- `Loader::load()` takes the library (`libraphp.so`) and its C header (`raphp.h`). [Installation](installation.md)
  says where they come from; a packed application finds the shim it carries with `ShimLocator` instead
  ([Deployment](deployment.md)). Every way loading can fail (FFI missing or switched off, a file that cannot be
  read, a library of another version) throws a `ShimLoadException` that says what to do.
- `start(['backend' => 'window'])` opens real windows (Wayland or X11). `start()` with no settings starts the
  **headless** backend: the same widgets, layout and drawing with no screen, for [tests](testing.md#testing-a-screen).
- With workers, pass the supervisor as the fourth argument: `new Application($kernel, $shim, $logger, $supervisor)`.
  `run()` then starts the workers too, and stops them after the windows close.

> **Note:** A process can start the window backend only once. If the window system goes away, the application ends
> with exit code 1; it cannot open a new shim in the same process.

### Application options

All are named constructor arguments of [`Application`](../api/Ui.md#application):

| Option | Default | What it does |
|---|---|---|
| `supervisor` | null | the workers to start and stop with the application |
| `quitWhenLastWindowCloses` | true | quit with 0 when no window is left |
| `continueWithoutUi` | false | when the shim fails, carry on without windows instead of stopping with 1 |
| `textDebounce` | 0.3 | seconds of quiet typing before a text input's `onChange` ([Text Input](text-input.md)) |
| `themeMode`, `lightTheme`, `darkTheme` | follow the desktop | see [Themes](themes.md) |
| `events`, `middleware` | none | a PSR-14 dispatcher and handler middleware ([Handling Events](ui-events.md)) |

## Opening and closing windows

`open()` shows a screen in a new window and returns the window's id:

```php
$main = $app->open(new CounterScreen(), new Window(title: 'Counter', width: 320, height: 160));
$help = $app->open(new HelpScreen(), new Window(title: 'Help'));

$app->close($help);
```

- A [`Window`](../api/Ui.md#window) has a `title` (at most 1 KiB of UTF-8) and a `width` and `height` in logical
  pixels (1 to 100,000; 800 by 600 by default). The window system may give the window another size.
- You can open windows before `run()` or at any time during it, from a handler for instance. Each window has its
  own screen and its own state.
- The user closing a window closes it. `$app->close($id)` does the same from code. When the last window closes, the
  application quits with exit code 0.
- `$app->windows()` lists the ids of the open windows.

> **Note:** A window's title and size are fixed once it is open, and PHP is not told when the user resizes it.

## Running and exit codes

`run()` starts the workers, shows the windows and waits. It returns the exit code, which you hand to `exit()`:

| Code | When |
|---|---|
| 0 | the last window was closed, or `$app->quit()` was called |
| the code you chose | `$app->quit(3)`; the first request to stop decides |
| 1 | the UI failed (the shim or the window system went away), or an exception reached the top |
| 130, 143 | Ctrl-C (SIGINT) or SIGTERM |

On the way out the windows close first, then the workers finish their calls in flight and stop
([Masters and Workers](masters-and-workers.md)).

`run()` also takes a function that runs once everything has started. The window stays open after it returns:

```php
exit($app->run(static function (Application $app) use ($supervisor): void {
    $supervisor->awaitReady('files');
    // the workers are ready: start something, read $app->state($window), ...
}));
```

## Screens

A screen is a class with two methods: its **initial state**, and the widgets for a given state.

```php
<?php // src/CounterScreen.php

declare(strict_types=1);

namespace App;

use Raphp\Ui\Screen\Screen;
use Raphp\Ui\Screen\ScreenState;
use Raphp\Ui\Widget\Button;
use Raphp\Ui\Widget\Column;
use Raphp\Ui\Widget\Label;
use Raphp\Ui\Widget\Widget;

/** @implements Screen<CounterState> */
final class CounterScreen implements Screen
{
    public function initialState(): object
    {
        return new CounterState();
    }

    public function build(ScreenState $state): Widget
    {
        $now = $state->get();

        return new Column(padding: 16, gap: 8, children: [
            new Label(text: "Clicked {$now->count} times", key: 'count'),
            new Button(
                label: 'Add one',
                key: 'add',
                onClick: static fn() => $state->update(count: $state->get()->count + 1),
            ),
        ]);
    }
}
```

`build()` must be a plain function of the state: the same state gives the same widgets. Do not read the clock,
a file or a worker in it. Anything the screen needs from outside (a `WorkerClient`, the theme) goes in its
constructor. [Widgets and Layout](widgets.md) lists the widgets.

## Screen state

The state is your own `final readonly` class. Every property is a promoted constructor parameter:

```php
<?php // src/CounterState.php

declare(strict_types=1);

namespace App;

final readonly class CounterState
{
    public function __construct(
        public int $count = 0,
    ) {}
}
```

[`ScreenState`](../api/Ui-Screen.md#screenstate) holds it. `get()` returns the current state, and `update()` changes
properties by name:

```php
$state->update(count: 3);
$state->update(busy: false, status: 'Done.');
```

- `update()` builds the next state **through your constructor**, so PHP's types and your own checks run on every
  change. A wrong type, an unknown name or a change without a name throws `InvalidStateException`. An exception
  your constructor throws passes through, and the state stays as it was.
- A state class that is not `final readonly`, or has a property that is not a promoted constructor parameter, is
  refused with `InvalidStateException` when the window opens.
- `replace($next)` swaps in a whole new state of the same class.
- Code outside the screen (a timer, the function given to `run()`) reaches a window's state with
  `$app->state($windowId)`.

## When a screen renders again

The framework calls `build()` again when:

- the state really changed: an `update()` that leaves every property identical (`===`) is not a change;
- the theme changed (the desktop switched to dark, or you called `setThemeMode()`).

However many changes happen in one turn of the event loop, the window renders **once**, at the end of the turn. The
framework compares the new widgets with the last ones and sends the shim only the difference. A new closure for the
same handler is not a difference.

If `build()` throws, the error is logged and the window keeps what it showed; the next good state renders.

## Not built yet

The desktop UI covers the widgets on [Widgets and Layout](widgets.md) and nothing more. These are **not** available
from PHP yet:

- **Menus**, menu bars and context menus as framework widgets. The shim can draw them, but no PHP widget wraps them.
- **File dialogs** (open, save, choose a folder) and a **tray icon**. The shim has them; the framework does not
  expose them yet.
- **Keyboard shortcuts**, and key, focus or pointer handlers on widgets. Key events can be heard through a PSR-14
  dispatcher ([Handling Events](ui-events.md#other-events-keys-focus-pointer)). Moving the focus from PHP is not
  possible either.
- Reading or writing the **clipboard** from PHP ([Text Input](text-input.md#the-clipboard)).
- **Virtualized lists and tables**, tabs, and other widgets beyond the nine listed. A long list is a `ScrollView`
  holding every row.
- **Images**, text wrapping and text sizes.
- Multi-line text input.
- Changing a window's title or size after it opened, and hearing about resizes.
- Accessibility: roles and labels are recorded, but no screen reader receives them.
