# `Raphp\Ui\Tree`

Generated from the code; do not edit by hand ([index](README.md)).

## TextRevisions

`final class Raphp\Ui\Tree\TextRevisions`

For each text input, the revision of the user's text that the application has been told about
(`docs/protocol/text-input.md`, R15 rule 6).

The shim counts the user's changes to an input's text (the revision only goes up; a PHP set does not change it).
Event dispatch records a revision when it hands the text to the application (`onChange`, `onSubmit`); the virtual
tree sends that revision as `base_rev` with every new `text`. If the user has typed since, the shim refuses the
set (`stale_text`) and keeps what the user typed: a value built from older state never overwrites newer typing.

### TextRevisions::committed()

```php
public function committed(int $widget, int $revision): void
```

Records that the application has been told the text at `$revision` (a lower one than known is ignored).

### TextRevisions::baseOf()

```php
public function baseOf(int $widget): int
```

The revision the application's value of this input is based on: 0 when it has been told of no typing.

### TextRevisions::forget()

```php
public function forget(int $widget): void
```

Forgets a widget that is gone.

## VirtualTree

`final class Raphp\Ui\Tree\VirtualTree` implements `Raphp\Ui\Tree\WidgetLookup`

What one window shows, as the shim has it, and the commands that turn it into the next render
(`docs/protocol/virtual-tree.md`).

`render()` compares the new widgets with the last ones and returns the shim commands for the difference, in the
order they must be applied. They belong in **one** batch: the shim tidies up focus and hover only after a batch,
so a focused widget that is moved (detached, then inserted again) keeps its focus only if both happen in one.

**Identity.** A widget keeps its shim id from one render to the next while it is "the same": the same parent, the
same key among its siblings (or, for a widget with no key, the same position among the siblings with no key),
and the same type. Otherwise it is destroyed and a new one is made, with a new id.

**Minimal.** A widget whose properties did not change gets no command; one that changed gets one `widget.set`
with only the changed properties; a whole subtree that goes is one `widget.destroy`; of the children that stay
under one parent, those in the longest run already in the right order stay put and only the others move
(`widget.remove`, then `widget.insert`).

**Typed text (R15, rule 6).** With `TextRevisions`, a changed `text` of a text input goes in a `widget.set` of its
own, with `base_rev`: the revision the application's value is based on. The shim refuses it (`stale_text`) if the
user has typed since, and keeps the user's text.

**Late events (R15).** `widget()` answers for the widgets of the last render only. An event about a widget the
last render removed (a click the user made before the destroy took effect) finds nothing and is ignored, and,
since ids are never reused, it can never be taken for an event about a newer widget.

### VirtualTree::__construct()

```php
public function __construct(
    private readonly int $window,
    private readonly Raphp\Ui\Tree\WidgetIds $ids,
    private readonly ?Raphp\Ui\Tree\TextRevisions $revisions = NULL,
)
```

- `@param` positive-int $window the shim's id of the window this tree fills; the window itself is made elsewhere
- `@param` ?TextRevisions $revisions when given, a new `text` of a text input carries `base_rev` (R15 rule 6)

### VirtualTree::render()

```php
public function render(Raphp\Ui\Widget\Widget $root): array
```

Makes the shim show `$root`: the commands for the difference from the last render, possibly none.

- `@return` list<array<string, mixed>>

### VirtualTree::clear()

```php
public function clear(): array
```

Takes everything away: the commands that destroy the whole tree (the window stays, with no root).

- `@return` list<array<string, mixed>>

### VirtualTree::widget()

```php
public function widget(int $id): ?Raphp\Ui\Widget\Widget
```

The widget the last render gave this shim id, or null when there is none (never made here, or removed since).
Its handlers are the ones to run for an event about it.

### VirtualTree::rootId()

```php
public function rootId(): ?int
```

The shim id of the root widget, or null before the first render and after `clear()`.

### VirtualTree::size()

```php
public function size(): int
```

How many widgets the last render left in the shim.

### VirtualTree::childIds()

```php
public function childIds(int $id): array
```

The shim ids of a widget's children, in order (empty for an unknown id): how the tree believes the shim has
them, for tests and diagnostics.

- `@return` list<int>

## WidgetIds

`final class Raphp\Ui\Tree\WidgetIds`

Hands out the shim's widget ids: 1, 2, 3, ... and never one twice (`docs/protocol/shim-commands.md`: ids only go
up and are never reused). One series per shim, shared by every window's tree, so two windows never use one id.

Because an id is never reused, an event that names the id of a destroyed widget can never be mistaken for one
about a newer widget (R15, rule 4).

### WidgetIds::next()

```php
public function next(): int
```

- `@return` positive-int

### WidgetIds::last()

```php
public function last(): int
```

The last id handed out, 0 before the first.

- `@return` int<0, max>

## WidgetLookup

`interface Raphp\Ui\Tree\WidgetLookup`

Finds the widget the last render gave a shim id, for an event that names it.

### WidgetLookup::widget()

```php
abstract public function widget(int $id): ?Raphp\Ui\Widget\Widget
```

The widget, or null when no current render has it (never made, or removed since: R15).
