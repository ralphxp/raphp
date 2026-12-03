# Accessibility through AccessKit (design note, plan P8.7)

How Raphp's windows would become usable with a screen reader and other assistive technology. Nothing here is built. Since P4.1, every widget has a role and an optional label in PHP, but they stop at PHP: the shim never receives them. This note says what has to be added on each side, and in what order.

Status: **Proposed** (FRAMEWORK D92). It updates section 8.10, which assumed AccessKit's C API. The shim is written in Rust, so it would use AccessKit's Rust crates directly.

## What exists today

| Part | State |
|---|---|
| Roles | `Raphp\Ui\Widget\Role`, one per widget type, named as in AccessKit: `group`, `scroll_view`, `label`, `button`, `check_box`, `text_input`, `progress_indicator`, `canvas`. |
| Labels | `accessibleLabel()` on every widget, at most 1 KiB. A label, button or checkbox has visible text that can serve when no label is given. |
| Stable identity | The virtual tree (P4.2) keeps a widget's shim id across renders. An assistive technology needs exactly this to follow a node. |
| Focus and keyboard | The shim owns the focus. Tab moves it, Enter and Space click, the arrow keys move within menus (`docs/protocol/input.md`). |
| Bounds | The shim knows every widget's rectangle after layout (taffy). |
| Sent to the shim | **Neither the role nor the label.** `widget.create` carries the type; the label is not a property. |

## How AccessKit fits

AccessKit is a set of Rust crates. The application describes its user interface as a tree of nodes: role, name, bounds, states, the actions a node supports. A platform adapter serves that tree to the system's accessibility interface:

- AT-SPI over D-Bus on Linux, which Orca and other screen readers use;
- UI Automation on Windows;
- NSAccessibility on macOS.

An adapter for winit (`accesskit_winit`) ties this to the window the shim already uses.

The shim would be the only part to talk to AccessKit. PHP keeps describing widgets; the shim turns its own model into AccessKit's tree.

```
PHP widget (role, accessibleLabel)
  → widget.create / widget.set  (two new properties)
  → shim model (keeps them)
  → after layout: AccessKit tree updates (only the nodes that changed)
  → accesskit_winit adapter → AT-SPI (Linux), UIA (Windows), NSAccessibility (macOS)
  ← actions from the screen reader (click, focus, set value, scroll)
  → the shim's existing input path → the same events PHP already handles
```

## The changes

### In the protocol

- Two optional properties on every widget: `a11y_label` (string) and `a11y_role`, for a role other than the type's own, such as a `group` that is a list.
- The ABI's minor version goes up (new properties only). An older shim answers `unknown_prop` for them, so PHP must send them only to a shim that knows them.

### In PHP

- `Tree` sends the role when it differs from the type's default, and the label when there is one.
- The default label: a button's or checkbox's `label`, a label's `text`. An image-like `Canvas` with no `accessibleLabel` gets a development warning, because a screen reader has nothing to say about it.

### In the shim

1. **Keep the values** on each node of the model.
2. **Build the tree.** A function from the model to AccessKit nodes, for each widget:
   - the role, the name and the bounds after layout;
   - the states: disabled, checked, focused, and for a progress bar its value from 0 to 1;
   - the supported actions.

   A text input also needs its value, its caret and its selection. AccessKit describes text in runs with each character's position, which cosmic-text already knows. This is the largest single piece of work.
3. **Send updates.** After each batch, only the nodes that changed. The virtual-tree diff already says which those are. The adapter is told about focus moves too.
4. **Take actions.** A screen reader's *click* goes through the same path as Enter on a focused widget. *Focus* moves the focus. *Set value* on a text input becomes an edit. *Scroll into view* scrolls the nearest scroll view. PHP needs no new events: it hears the usual `click`, `focus.changed` and `text.changed`.
5. **Menus and overlays** (P3.12a) become `menu` and `menu_item` nodes, with the menu as a child of its window while it is open.

### What stays out at first

- Children inside a canvas. A canvas is one node with a label.
- Live regions, which announce changes without a focus move. They would come with a way for PHP to say that a widget's text is an announcement.
- High contrast and text scaling. Those are theming (P4.9), not AccessKit.

## Steps, and how each is tested

| Step | Size | Done when |
|---|---|---|
| A1. The two properties, end to end (protocol, PHP, the shim's model) | S | Golden-file tests; an older shim refused cleanly |
| A2. The tree from the model, without an adapter | M | Rust tests: a model gives the expected nodes, roles, names, bounds and states; one change gives one node update |
| A3. The adapter on Linux (`accesskit_winit`, AT-SPI) | M | Orca reads hello-gui's buttons and checkbox. An automated test reads the tree over D-Bus in the virtual compositor (`docs/WINDOW_CHECKLIST.md`) |
| A4. Actions from the screen reader | S | A click through AT-SPI reaches PHP as `click` |
| A5. Text inputs: value, caret, selection | M | Orca reads and edits a text input |
| A6. Menus and overlays | S | Orca reads an open menu |

## Costs and risks

- **Size and dependencies.** The adapter brings AT-SPI code over D-Bus. The shim already depends on zbus for the portal, so part of this is shared. The shim's size is measured before and after A3.
- **Work when nobody listens.** AT-SPI adapters are designed to stay idle until a client connects. That has to be checked: the shim must not build trees for nobody.
- **The UI thread.** The adapter runs on the shim's UI thread, as winit does. On macOS this carries the same main-thread question as the rest of the shim (`docs/PLATFORMS.md`).
- **Versions.** The crate versions are chosen when A3 is built, and checked against winit 0.30.
