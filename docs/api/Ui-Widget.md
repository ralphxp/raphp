# `Raphp\Ui\Widget`

Generated from the code; do not edit by hand ([index](README.md)).

## Button

`final readonly class Raphp\Ui\Widget\Button` implements `Raphp\Ui\Widget\Widget`

A push button. `onClick` runs on a click, Enter or Space while it has the focus.

### Button::__construct()

```php
public function __construct(
    public string $label = '',
    public bool $enabled = true,
    public ?Closure $onClick = NULL,
    public float $grow = 0.0,
    public ?string $key = NULL,
    public ?string $accessibleLabel = NULL,
)
```

- `@param` string $label at most 64 KiB of UTF-8
- `@param` (Closure(UiEvent): mixed)|null $onClick runs on a click (P4.4); it may take no arguments
- `@throws` InvalidWidgetException when a value is out of range

### Button::type()

```php
public function type(): string
```

### Button::role()

```php
public function role(): Raphp\Ui\Widget\Role
```

### Button::key()

```php
public function key(): ?string
```

### Button::accessibleLabel()

```php
public function accessibleLabel(): ?string
```

### Button::props()

```php
public function props(): array
```

### Button::children()

```php
public function children(): array
```

## Canvas

`final readonly class Raphp\Ui\Widget\Canvas` implements `Raphp\Ui\Widget\Widget`

Custom drawing (FRAMEWORK 8.9): a draw list of `rect`, `line`, `path`, `circle` and `text` operations in logical
pixels from the canvas's corner (`docs/protocol/canvas.md`). Each operation is checked by the shim, which refuses
a wrong list whole and keeps the old drawing; here only its shape and length are checked. Animation belongs in
the shim: setting a new list for every frame is possible but costly (F68).

Properties:

- `readonly array $ops`

### Canvas::__construct()

```php
public function __construct(
    array $ops = [],
    public float $width = 200.0,
    public float $height = 150.0,
    public float $grow = 0.0,
    public ?string $key = NULL,
    public ?string $accessibleLabel = NULL,
)
```

- `@param` array<array-key, array<string, mixed>> $ops a list of at most 4,096 operations
- `@param` float $width logical pixels, 0 to 10,000
- `@param` float $height logical pixels, 0 to 10,000
- `@throws` InvalidWidgetException when a value is out of range or `ops` is not a list

### Canvas::type()

```php
public function type(): string
```

### Canvas::role()

```php
public function role(): Raphp\Ui\Widget\Role
```

### Canvas::key()

```php
public function key(): ?string
```

### Canvas::accessibleLabel()

```php
public function accessibleLabel(): ?string
```

### Canvas::props()

```php
public function props(): array
```

### Canvas::children()

```php
public function children(): array
```

## Checkbox

`final readonly class Raphp\Ui\Widget\Checkbox` implements `Raphp\Ui\Widget\Widget`

A check box with a label. The shim does not change `checked` by itself: a click calls `onToggle`, and the box
shows what the next render says.

### Checkbox::__construct()

```php
public function __construct(
    public string $label = '',
    public bool $checked = false,
    public bool $enabled = true,
    public ?Closure $onToggle = NULL,
    public float $grow = 0.0,
    public ?string $key = NULL,
    public ?string $accessibleLabel = NULL,
)
```

- `@param` string $label at most 64 KiB of UTF-8
- `@param` (Closure(bool, UiEvent): mixed)|null $onToggle runs on a click with the value the box asks for, `!checked` (P4.4)
- `@throws` InvalidWidgetException when a value is out of range

### Checkbox::type()

```php
public function type(): string
```

### Checkbox::role()

```php
public function role(): Raphp\Ui\Widget\Role
```

### Checkbox::key()

```php
public function key(): ?string
```

### Checkbox::accessibleLabel()

```php
public function accessibleLabel(): ?string
```

### Checkbox::props()

```php
public function props(): array
```

### Checkbox::children()

```php
public function children(): array
```

## Column

`final readonly class Raphp\Ui\Widget\Column` implements `Raphp\Ui\Widget\Widget`

Lays its children out as a vertical stack (flexbox, `docs/protocol/layout.md`): each keeps at least its own size, and
the space left over goes to the children with a `grow`.

Properties:

- `readonly array $children`

### Column::__construct()

```php
public function __construct(
    array $children = [],
    public float $gap = 0.0,
    public float $padding = 0.0,
    public float $grow = 0.0,
    public ?string $key = NULL,
    public ?string $accessibleLabel = NULL,
)
```

- `@param` array<array-key, Widget|null> $children in order; a null is left out
- `@param` float $gap logical pixels between two children, 0 to 10,000
- `@param` float $padding logical pixels inside the edge, 0 to 10,000
- `@param` float $grow its share of the space left over in its own parent, 0 to 1,000
- `@throws` InvalidWidgetException when a value is out of range or two children have the same key

### Column::type()

```php
public function type(): string
```

### Column::role()

```php
public function role(): Raphp\Ui\Widget\Role
```

### Column::key()

```php
public function key(): ?string
```

### Column::accessibleLabel()

```php
public function accessibleLabel(): ?string
```

### Column::props()

```php
public function props(): array
```

### Column::children()

```php
public function children(): array
```

## InvalidWidgetException

`final class Raphp\Ui\Widget\InvalidWidgetException` extends `Raphp\Error\RaphpException`

A widget was given a value the shim would refuse (a number out of range, text too long or not UTF-8, two siblings
with the same key). Thrown when the widget is made, so the mistake points at the line that made it.

## Label

`final readonly class Raphp\Ui\Widget\Label` implements `Raphp\Ui\Widget\Widget`

One line of text.

### Label::__construct()

```php
public function __construct(
    public string $text = '',
    public float $grow = 0.0,
    public ?string $key = NULL,
    public ?string $accessibleLabel = NULL,
)
```

- `@param` string $text at most 64 KiB of UTF-8
- `@throws` InvalidWidgetException when a value is out of range

### Label::type()

```php
public function type(): string
```

### Label::role()

```php
public function role(): Raphp\Ui\Widget\Role
```

### Label::key()

```php
public function key(): ?string
```

### Label::accessibleLabel()

```php
public function accessibleLabel(): ?string
```

### Label::props()

```php
public function props(): array
```

### Label::children()

```php
public function children(): array
```

## ProgressBar

`final readonly class Raphp\Ui\Widget\ProgressBar` implements `Raphp\Ui\Widget\Widget`

How far a task has got, from 0 to 1. `indeterminate` shows a sweeping bar the shim animates by itself, for work
whose length is unknown; `value` is then ignored.

### ProgressBar::__construct()

```php
public function __construct(
    public float $value = 0.0,
    public bool $indeterminate = false,
    public float $grow = 0.0,
    public ?string $key = NULL,
    public ?string $accessibleLabel = NULL,
)
```

- `@param` float $value 0 to 1
- `@throws` InvalidWidgetException when a value is out of range

### ProgressBar::type()

```php
public function type(): string
```

### ProgressBar::role()

```php
public function role(): Raphp\Ui\Widget\Role
```

### ProgressBar::key()

```php
public function key(): ?string
```

### ProgressBar::accessibleLabel()

```php
public function accessibleLabel(): ?string
```

### ProgressBar::props()

```php
public function props(): array
```

### ProgressBar::children()

```php
public function children(): array
```

## Role

`enum Raphp\Ui\Widget\Role`: `string`

What a widget is for, independent of how it looks (FRAMEWORK 8.10). Every widget has one from the start so that
accessibility, when it is built, has the data it needs. The names follow AccessKit's roles where one fits.

Cases:

- `Group = 'group'`
- `ScrollView = 'scroll_view'`
- `Label = 'label'`
- `Button = 'button'`
- `CheckBox = 'check_box'`
- `TextInput = 'text_input'`
- `ProgressIndicator = 'progress_indicator'`
- `Canvas = 'canvas'`

## Row

`final readonly class Raphp\Ui\Widget\Row` implements `Raphp\Ui\Widget\Widget`

Lays its children out as a horizontal stack (flexbox, `docs/protocol/layout.md`): each keeps at least its own size, and
the space left over goes to the children with a `grow`.

Properties:

- `readonly array $children`

### Row::__construct()

```php
public function __construct(
    array $children = [],
    public float $gap = 0.0,
    public float $padding = 0.0,
    public float $grow = 0.0,
    public ?string $key = NULL,
    public ?string $accessibleLabel = NULL,
)
```

- `@param` array<array-key, Widget|null> $children in order; a null is left out
- `@param` float $gap logical pixels between two children, 0 to 10,000
- `@param` float $padding logical pixels inside the edge, 0 to 10,000
- `@param` float $grow its share of the space left over in its own parent, 0 to 1,000
- `@throws` InvalidWidgetException when a value is out of range or two children have the same key

### Row::type()

```php
public function type(): string
```

### Row::role()

```php
public function role(): Raphp\Ui\Widget\Role
```

### Row::key()

```php
public function key(): ?string
```

### Row::accessibleLabel()

```php
public function accessibleLabel(): ?string
```

### Row::props()

```php
public function props(): array
```

### Row::children()

```php
public function children(): array
```

## ScrollView

`final readonly class Raphp\Ui\Widget\ScrollView` implements `Raphp\Ui\Widget\Widget`

Shows one child that may be larger than itself, scrolled by the wheel in the shim (the offset never crosses to
PHP per scroll step). Give it a `grow`, or it is only as large as its child and never scrolls.

### ScrollView::__construct()

```php
public function __construct(
    public ?Raphp\Ui\Widget\Widget $child = NULL,
    public float $grow = 0.0,
    public ?string $key = NULL,
    public ?string $accessibleLabel = NULL,
)
```

- `@throws` InvalidWidgetException when a value is out of range

### ScrollView::type()

```php
public function type(): string
```

### ScrollView::role()

```php
public function role(): Raphp\Ui\Widget\Role
```

### ScrollView::key()

```php
public function key(): ?string
```

### ScrollView::accessibleLabel()

```php
public function accessibleLabel(): ?string
```

### ScrollView::props()

```php
public function props(): array
```

### ScrollView::children()

```php
public function children(): array
```

## TextInput

`final readonly class Raphp\Ui\Widget\TextInput` implements `Raphp\Ui\Widget\Widget`

A one-line text field. The shim edits the text itself as the user types (`docs/protocol/text-input.md`); `value`
is what the application last decided the text is, and a render does not overwrite newer typing (P4.6, R15).

### TextInput::__construct()

```php
public function __construct(
    public string $value = '',
    public string $placeholder = '',
    public bool $enabled = true,
    public ?Closure $onChange = NULL,
    public ?Closure $onSubmit = NULL,
    public float $grow = 0.0,
    public ?string $key = NULL,
    public ?string $accessibleLabel = NULL,
)
```

- `@param` string $value the text, at most 64 KiB of UTF-8 (the shim's property `text`)
- `@param` string $placeholder shown while the text is empty
- `@param` (Closure(string, UiEvent): mixed)|null $onChange runs when the user changed the text, with the whole text (P4.4)
- `@param` (Closure(string, UiEvent): mixed)|null $onSubmit runs on Enter, with the text (P4.4)
- `@throws` InvalidWidgetException when a value is out of range

### TextInput::type()

```php
public function type(): string
```

### TextInput::role()

```php
public function role(): Raphp\Ui\Widget\Role
```

### TextInput::key()

```php
public function key(): ?string
```

### TextInput::accessibleLabel()

```php
public function accessibleLabel(): ?string
```

### TextInput::props()

```php
public function props(): array
```

### TextInput::children()

```php
public function children(): array
```

## Widget

`interface Raphp\Ui\Widget\Widget`

One node of what a screen's `build()` returns: an immutable value object, made with a constructor and named
arguments, checked when it is made.

A widget describes; it does not live in the shim. The virtual tree (P4.2) compares two descriptions and sends the
shim only the difference, so a widget has no shim id of its own. Its identity across renders is its place: its
parent, then its `key` among its siblings if it has one, otherwise its position, and its type.

Handlers are typed properties of the widgets that have them (`Button::$onClick`, `Checkbox::$onToggle`,
`TextInput::$onChange` and `$onSubmit`), each with the exact arguments event dispatch passes (P4.4). They are not
part of the comparison between renders: a new closure for the same event changes nothing in the shim.

### Widget::type()

```php
abstract public function type(): string
```

The shim's widget type (`docs/protocol/shim-commands.md`), such as `button`.

### Widget::role()

```php
abstract public function role(): Raphp\Ui\Widget\Role
```

What the widget is for (accessibility).

### Widget::key()

```php
abstract public function key(): ?string
```

Its identity among its siblings, kept across renders even when siblings are added, removed or moved. Unique
among the children of one parent; null means "my position is my identity".

### Widget::accessibleLabel()

```php
abstract public function accessibleLabel(): ?string
```

The name assistive technology reads when the visible text is not enough (an icon button).

### Widget::props()

```php
abstract public function props(): array
```

The shim properties of this widget, every one with its value (defaults included), in the shim's names.

- `@return` array<string, bool|float|string|list<array<string, mixed>>>

### Widget::children()

```php
abstract public function children(): array
```

- `@return` list<Widget>
