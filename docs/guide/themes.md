# Themes

A theme is the look of every window: the colors the widgets are drawn with, the font family, and spacing tokens for
your screens. By default an application follows the desktop's light or dark setting.

## Following the desktop

You need nothing for this. An `Application` uses the light theme, `new Theme()`, and switches to the dark one,
`Theme::dark()`, when the desktop asks for dark, and back again when it changes. Every window renders again at the
switch.

> **Note:** The desktop's setting is read from the Settings portal (xdg-desktop-portal). Without one, the application
> stays light. The answer arrives just after the window loop starts, so a window may show light for a moment before
> turning dark.

## Choosing light or dark

`ThemeMode` decides which theme is used: `System` (the default), `Light` or `Dark`.

```php
use Raphp\Ui\Application;
use Raphp\Ui\Theme\ThemeMode;

$app = new Application(new Kernel($logger), $shim, $logger, themeMode: ThemeMode::Dark);
```

Change it while the application runs, from a settings screen for instance, with `setThemeMode()`. It takes effect at
once:

```php
new Button(label: 'Dark', key: 'dark', onClick: static fn() => $app->setThemeMode(ThemeMode::Dark)),
```

## Custom colors and tokens

[`Theme`](../api/Ui-Theme.md#theme) takes named arguments for whatever you want to change; the rest keep their
default. `new Theme(...)` changes the light look, `Theme::dark(...)` the dark one. Give both to the application:

```php
use Raphp\Ui\Theme\Spacing;
use Raphp\Ui\Theme\Theme;

$app = new Application(
    new Kernel($logger),
    $shim,
    $logger,
    lightTheme: new Theme(accent: '#C0392B', spacing: new Spacing(large: 20)),
    darkTheme: Theme::dark(accent: '#E5534B', background: '#101418'),
);
```

| Token | Light | Dark | Used for |
|---|---|---|---|
| `background` | `#FFFFFF` | `#1E1E1E` | the window, and the inside of inputs and check boxes |
| `text` | `#202020` | `#E6E6E6` | text |
| `textDisabled` | `#9A9A9A` | `#6E6E6E` | the text of a disabled widget |
| `placeholder` | `#8A8A8A` | `#8A8A8A` | a text input's placeholder |
| `button`, `buttonHover`, `buttonPressed` | `#E6E6E6`, `#D8D8D8`, `#C4C4C4` | `#3A3A3A`, `#454545`, `#525252` | buttons |
| `border`, `borderHover` | `#B4B4B4`, `#808080` | `#5A5A5A`, `#8A8A8A` | outlines |
| `accent` | `#2D6CDF` | `#4C8DF6` | the focus ring, progress, a checked box, the selection |
| `track` | `#DCDCDC` | `#3A3A3A` | the empty part of a progress bar |
| `fontFamily` | null | null | the font of all text; null is the system's sans-serif |
| `spacing` | `new Spacing()` | `new Spacing()` | tokens for your screens' `gap` and `padding` |

- Colors are `#RRGGBB` or `#RRGGBBAA`. Anything else throws `InvalidWidgetException` when the theme is made.
- A `fontFamily` the system does not have falls back to its sans-serif. The headless backend always uses its own
  bundled font, so test pictures stay the same on every machine.
- [`Spacing`](../api/Ui-Theme.md#spacing) has `xsmall` (4), `small` (8), `medium` (12), `large` (16) and `xlarge`
  (24), in logical pixels.

> **Note:** Sizes are not themed: corner radius, border width, the 14 px text and the widgets' own sizes are fixed.
> There is no per-widget color or text size.

## Reading the theme in a screen

A screen that needs the tokens, for spacing or to color a canvas, takes the application's `CurrentTheme` in its
constructor and reads it in `build()`. The application changes what it holds when the theme switches and renders
every window again, so the screen follows:

```php
<?php // src/ThemedScreen.php

declare(strict_types=1);

namespace App;

use Raphp\Ui\Screen\Screen;
use Raphp\Ui\Screen\ScreenState;
use Raphp\Ui\Theme\ColorScheme;
use Raphp\Ui\Theme\CurrentTheme;
use Raphp\Ui\Widget\Canvas;
use Raphp\Ui\Widget\Column;
use Raphp\Ui\Widget\Label;
use Raphp\Ui\Widget\Widget;

/** @implements Screen<CounterState> */
final class ThemedScreen implements Screen
{
    public function __construct(private readonly CurrentTheme $theme) {}

    public function initialState(): object
    {
        return new CounterState();
    }

    public function build(ScreenState $state): Widget
    {
        $theme = $this->theme->get();
        $space = $theme->spacing;

        return new Column(padding: $space->large, gap: $space->medium, children: [
            new Label(text: $theme->scheme === ColorScheme::Dark ? 'Dark mode' : 'Light mode'),
            new Canvas(width: 120, height: 24, ops: [
                ['op' => 'rect', 'x' => 0, 'y' => 0, 'w' => 120, 'h' => 24, 'radius' => 4, 'fill' => $theme->accent],
            ]),
        ]);
    }
}
```

```php
$app->open(new ThemedScreen($app->currentTheme()), new Window(title: 'Themed'));
```

`$theme->scheme` is `ColorScheme::Light` or `ColorScheme::Dark`, whichever variant is in use.
