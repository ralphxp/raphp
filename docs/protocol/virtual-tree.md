# The virtual tree (PHP), plan P4.2

`Raphp\Ui\Tree\VirtualTree` keeps, for one window, the widgets the shim has, and turns each new render of a screen into the shim commands for the difference (`shim-commands.md`). It is pure PHP: it returns commands and sends nothing.

## Identity

A widget keeps its shim id from one render to the next while it is the same widget:

1. **the same parent** (a widget never moves between parents; a key is only unique among siblings);
2. **the same key** among its siblings, or, for a widget with no key, **the same position among the siblings with no key** (so adding or removing a keyed sibling does not disturb the unkeyed ones);
3. **the same type** (`label`, `button`, ...).

The root follows the same rule: another type or another key at the root replaces the whole tree. Anything that is not the same widget is destroyed and a new one is made, with a **new id**: ids come from `WidgetIds`, one series per shim, never reused.

## What a render sends

| Change | Commands |
|---|---|
| First render | `widget.create` for every widget (all its properties), `widget.append` for each child, then `window.set_root` |
| Nothing changed | none (an empty list) |
| Properties changed | one `widget.set` per changed widget, with **only** the changed properties |
| A child added | `widget.create` (and its own subtree), then `widget.insert` at its position |
| A child (or subtree) removed | one `widget.destroy` (the shim destroys the subtree) |
| Children reordered | the children in the longest run already in order stay; each other one gets `widget.remove`, then `widget.insert` at its new position |
| Another type or key | `widget.destroy` of the old, `widget.create` of the new, `widget.insert` |
| Another root | `widget.destroy` of the old root, the new tree, `window.set_root` |
| `clear()` | `widget.destroy` of the root |

Within a parent the order is: destroys, then detaches (`widget.remove`), then, position by position, patches of the children that stay and inserts of those that move or are new. Before position `p` is handled the shim's list is the wanted children before `p` followed by the ones that stay, so every insert's index is simply `p`.

Handlers are not compared: a new closure for the same event sends nothing. The tree keeps the latest widgets, so the handlers it hands out are always those of the last render.

## Rules for whoever sends the commands

- **One render, one batch.** The shim tidies up focus, hover and the pressed button only after a batch (`input.rs`, `sync`). A focused widget that is moved (detached, then inserted again) keeps its focus only if both happen in the same batch. P4.3 must never split a render.
- **Text inputs (P4.6).** Given `TextRevisions`, a changed `text` of a text input goes in a `widget.set` of its own with `base_rev`, the revision the application's value is based on; the input's other changed properties go in a separate command first, so a `stale_text` refusal cannot take them with it. Without `TextRevisions` (the golden tests) the text is a plain property.

## Late events (R15)

`widget(int $id)` answers for the widgets of the last render only. The shim guarantees that an event about a widget a batch destroys arrives before that batch's `batch.done`, that no event about it comes after, and that ids are never reused. So an event read after the render that removed its widget finds nothing and is ignored, and it can never reach the widget that replaced it, which has a new id. Pinned by `VirtualTreeGoldenTest::testALateEventForARemovedWidgetFindsNothingAndCannotReachItsSuccessor` (golden `r15-late-event`), the first of the three R15 golden tests.

## How it is tested

- `php/tests/Ui/Tree/golden/*.json`: the exact commands of each case above, checked by hand.
- `VirtualTreeShimTest`: random screens changed a few edits at a time; after every render the patched window must report no error, hold as many widgets as the tree, and draw the same picture, pixel for pixel, as a window built from scratch.

Not done: depth and size limits are left to the shim (`limit` error, 64 levels, 100,000 widgets).
