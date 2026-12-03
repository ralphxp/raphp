# Widgets and Layout

A screen's `build()` returns a tree of widgets: immutable objects made with named arguments. This page lists every
widget, how they are laid out, and how a widget keeps its identity from one render to the next.

## Building a tree

```php
use Raphp\Ui\Widget\Button;
use Raphp\Ui\Widget\Column;
use Raphp\Ui\Widget\Label;
use Raphp\Ui\Widget\ProgressBar;
use Raphp\Ui\Widget\Row;

return new Column(padding: 16, gap: 8, children: [
    new Label(text: 'Scan a folder'),
    new Row(gap: 8, children: [
        new Button(label: 'Scan', key: 'scan', enabled: !$now->busy, onClick: fn() => $this->scan($state)),
        new Button(label: 'Cancel', key: 'cancel', enabled: $now->busy, onClick: fn() => $this->cancel()),
    ]),
    $now->busy ? new ProgressBar(indeterminate: true, key: 'progress') : null,
]);
```

- A `null` in `children` is left out, so a widget can appear only in some states.
- `children` must be a list. After `array_filter()`, wrap the result in `array_values()`.
- A value the shim would refuse throws `InvalidWidgetException` where the widget is made: a number out of range,
  text that is not UTF-8 or longer than 64 KiB, two siblings with the same key.

## The widgets

Every widget also takes `grow`, `key` and `accessibleLabel` (see below). The API reference has each constructor:
[`Raphp\Ui\Widget`](../api/Ui-Widget.md).

| Widget | What it is | Main options | Handler |
|---|---|---|---|
| `Column` | children stacked top to bottom | `children`, `gap`, `padding` | |
| `Row` | children side by side, left to right | `children`, `gap`, `padding` | |
| `Label` | one line of text | `text` | |
| `Button` | a push button | `label`, `enabled` | `onClick(UiEvent $event)` |
| `Checkbox` | a box with a label | `label`, `checked`, `enabled` | `onToggle(bool $checked, UiEvent $event)` |
| `TextInput` | one line of text the user edits | `value`, `placeholder`, `enabled` | `onChange(string $text, UiEvent $event)`, `onSubmit(string $text, UiEvent $event)` |
| `ProgressBar` | how far a task has got | `value` (0 to 1), `indeterminate` | |
| `ScrollView` | one `child` that may be larger than the view | `child` | |
| `Canvas` | your own drawing | `ops` (a draw list), `width`, `height` | |

A handler may take fewer arguments than it is given: `onClick: fn() => ...` is fine.
[Handling Events](ui-events.md) says when handlers run.

### Button and Checkbox

A disabled button sends no clicks. A button also clicks on Enter or Space while it has the keyboard focus.

A checkbox does not tick itself. A click calls `onToggle` with the value the box asks for, and the box shows what
your next render says:

```php
new Checkbox(
    label: 'Show hidden files',
    checked: $now->hidden,
    key: 'hidden',
    onToggle: static fn(bool $checked) => $state->update(hidden: $checked),
),
```

### ProgressBar

`value` goes from 0 to 1. With `indeterminate: true` the bar sweeps by itself, drawn by the shim, for work whose
length is unknown; `value` is then ignored.

### ScrollView

A scroll view shows part of its child and scrolls with the wheel, in the shim, with no round trip to PHP. Give it
a `grow`, or it is exactly as large as its child and never scrolls:

```php
new ScrollView(grow: 1, key: 'files', child: new Column(gap: 4, children: array_map(
    static fn(string $file): Label => new Label(text: $file, key: $file),
    $now->files,
))),
```

### Canvas

A canvas draws a list of operations: `rect`, `line`, `path`, `circle` and `text`, in logical pixels from the
canvas's top left corner. Colors are `#RRGGBB` or `#RRGGBBAA`.

```php
new Canvas(width: 200, height: 40, ops: [
    ['op' => 'rect', 'x' => 0, 'y' => 0, 'w' => 200, 'h' => 40, 'radius' => 4, 'fill' => '#2D6CDF'],
    ['op' => 'line', 'x1' => 0, 'y1' => 20, 'x2' => 200, 'y2' => 20, 'stroke' => '#FFFFFF', 'line_width' => 2],
    ['op' => 'text', 'x' => 8, 'y' => 12, 'text' => 'Load', 'fill' => '#FFFFFF', 'size' => 14],
]),
```

The list holds at most 4,096 operations. The shim checks it whole: an operation with a missing or unknown field
refuses the list, the canvas keeps its old drawing, and the refusal is logged as a warning. A canvas is redrawn by
the shim for free; sending a new list for every animation frame works but is costly.

> **Note:** A canvas has no images, gradients, curves, dashes or transforms. Text on a canvas is not wrapped.

## Layout

Layout is flexbox, done by the shim. Sizes are in logical pixels (the same at any screen scale).

- The **root** widget fills the window.
- A `Column` or `Row` puts `padding` on all four sides and `gap` between neighbours.
- **Across** the container (a column's width, a row's height) children stretch to fill it. **Along** it they take
  their own size.
- A widget is **never made smaller than its own size**. If the children do not fit, they overflow past the edge.
- `grow` (0 to 1000) shares out the space left over along the parent, in proportion. A text input with `grow: 1` in
  a row takes whatever the buttons leave:

```php
new Row(gap: 8, children: [
    new TextInput(value: $now->filter, placeholder: 'Filter', grow: 1, key: 'filter'),
    new Button(label: 'Clear', key: 'clear', onClick: static fn() => $state->update(filter: '')),
]),
```

Each widget's own size:

| Widget | Own size |
|---|---|
| `Label` | its text, on one line (text is not wrapped) |
| `Button` | its label plus 12 left and right and 6 above and below; at least 28 high |
| `Checkbox` | a 16 box, an 8 gap, then the label |
| `TextInput` | 160 by 28, whatever its text |
| `ProgressBar` | 160 by 8 |
| `Canvas` | its `width` and `height` (200 by 150 by default) |
| `Column`, `Row` | what its children, gaps and padding add up to |

> **Note:** There is no alignment, justification, margin, border, minimum or maximum size, wrapping or grid yet.
> Use `grow`, `gap`, `padding` and nested rows and columns.

## Keys and identity

Between two renders the framework decides which widgets are "the same" one. A widget that stays the same keeps
its place in the shim, its keyboard focus, its scroll position and the text the user is typing. A widget is the
same when it has the same parent and the same type, and:

- the same `key`, if it has one;
- otherwise the same position among its siblings that have no key.

Give a key to every widget in a list that can change (items added, removed or moved), and to every text input and
scroll view. Keys are strings, unique among the children of one parent, at most 256 bytes.

```php
new Column(children: array_map(
    static fn(Task $task): Checkbox => new Checkbox(label: $task->title, checked: $task->done, key: "task-{$task->id}"),
    $now->tasks,
)),
```

Without keys, removing the first item of a list makes every later item "become" its predecessor: the focus and
typed text stay at the position, not with the item.

## Theme tokens in widgets

Colors and the font come from the theme and apply to every widget by themselves. For sizes, read the theme's
spacing tokens instead of writing numbers, so all screens share one scale:

```php
$space = $this->theme->get()->spacing; // a CurrentTheme given to the screen's constructor

return new Column(padding: $space->large, gap: $space->medium, children: [/* ... */]);
```

The tokens are `xsmall` (4), `small` (8), `medium` (12), `large` (16) and `xlarge` (24). [Themes](themes.md)
shows how to get the `CurrentTheme` and how to change the tokens.

## Accessibility

Every widget has a role (button, check box, text input, ...) and takes an `accessibleLabel`, the name a screen
reader should use when the visible text is not enough.

> **Note:** No screen reader receives them yet: the roles and labels are recorded, but accessibility is not built.
