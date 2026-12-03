# `Raphp\Ui\Theme`

Generated from the code; do not edit by hand ([index](README.md)).

## ColorScheme

`enum Raphp\Ui\Theme\ColorScheme`: `string`

Light or dark: which variant a theme is, and what the desktop asks for.

Cases:

- `Light = 'light'`
- `Dark = 'dark'`

## CurrentTheme

`final class Raphp\Ui\Theme\CurrentTheme`

The theme an application is drawn with right now, for screens that need its tokens (spacing for gaps, colors for
a canvas). Give it to a screen when making it; the application changes what it holds when the desktop switches
between light and dark, and renders every window again, so a `build()` that reads it follows.

```php
$app->open(new FilesScreen($app->currentTheme(), $files));
// in build(): new Column(gap: $this->theme->get()->spacing->small, ...)
```

### CurrentTheme::__construct()

```php
public function __construct(private Raphp\Ui\Theme\Theme $theme)
```

### CurrentTheme::get()

```php
public function get(): Raphp\Ui\Theme\Theme
```

## Spacing

`final readonly class Raphp\Ui\Theme\Spacing`

Spacing tokens in logical pixels, for a screen's `gap` and `padding`: `new Column(gap: $theme->spacing->small)`.
One scale used everywhere keeps screens consistent and lets a theme make them denser or roomier.

### Spacing::__construct()

```php
public function __construct(
    public float $xsmall = 4.0,
    public float $small = 8.0,
    public float $medium = 12.0,
    public float $large = 16.0,
    public float $xlarge = 24.0,
)
```

- `@throws` InvalidWidgetException when a value is not from 0 to 10,000 (the shim's limit for a gap or padding)

## Theme

`final readonly class Raphp\Ui\Theme\Theme`

The look of an application (`docs/protocol/theme.md`): the colors the shim draws the widgets with, the font family
of the windows' text, and spacing tokens for screens. `new Theme()` is the light look; `Theme::dark()` the dark
one; either takes named arguments for the tokens to change:

```php
$light = new Theme(accent: '#C0392B');
$dark = Theme::dark(accent: '#E5534B');
```

Colors are `#RRGGBB` or `#RRGGBBAA`. `fontFamily` null is the system's sans-serif; a family the system does not
have falls back to it. The headless backend always uses its bundled font (D54).

### Theme::__construct()

```php
public function __construct(
    public Raphp\Ui\Theme\ColorScheme $scheme = \Raphp\Ui\Theme\ColorScheme::Light,
    public string $background = '#FFFFFF',
    public string $text = '#202020',
    public string $textDisabled = '#9A9A9A',
    public string $placeholder = '#8A8A8A',
    public string $button = '#E6E6E6',
    public string $buttonHover = '#D8D8D8',
    public string $buttonPressed = '#C4C4C4',
    public string $border = '#B4B4B4',
    public string $borderHover = '#808080',
    public string $accent = '#2D6CDF',
    public string $track = '#DCDCDC',
    public ?string $fontFamily = NULL,
    public Raphp\Ui\Theme\Spacing $spacing = new \Raphp\Ui\Theme\Spacing(),
)
```

- `@param` string $background a window's background, and the inside of inputs, check boxes and menus
- `@param` string $accent the focus ring, progress, a checked box, the selection
- `@param` string $track the empty part of a progress bar
- `@throws` InvalidWidgetException when a color is not `#RRGGBB` or `#RRGGBBAA`, or the family name is not valid

### Theme::dark()

```php
public static function dark(
    string $background = '#1E1E1E',
    string $text = '#E6E6E6',
    string $textDisabled = '#6E6E6E',
    string $placeholder = '#8A8A8A',
    string $button = '#3A3A3A',
    string $buttonHover = '#454545',
    string $buttonPressed = '#525252',
    string $border = '#5A5A5A',
    string $borderHover = '#8A8A8A',
    string $accent = '#4C8DF6',
    string $track = '#3A3A3A',
    ?string $fontFamily = NULL,
    Raphp\Ui\Theme\Spacing $spacing = new \Raphp\Ui\Theme\Spacing(),
): Raphp\Ui\Theme\Theme
```

The dark look, with any token changed by name.

- `@throws` InvalidWidgetException when a value is not valid

### Theme::toCommand()

```php
public function toCommand(): array
```

The `app.theme` command that makes the shim draw with this theme (`docs/protocol/theme.md`).

- `@return` array{op: 'app.theme', colors: array<string, string>, font_family: ?string}

## ThemeMode

`enum Raphp\Ui\Theme\ThemeMode`: `string`

Which theme an application uses: the one the desktop's light or dark setting asks for, or always one of them.

Cases:

- `System = 'system'`
- `Light = 'light'`
- `Dark = 'dark'`
