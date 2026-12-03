# Text Input

A `TextInput` is a one-line text field. The shim edits it by itself, at once: typing, the caret, the selection and
the clipboard keys never wait for PHP. Your screen hears about the text through `onChange` and `onSubmit`.

## A text input

Keep the text in your state, store it in `onChange`, and act on it in `onSubmit`:

```php
<?php // src/TodoScreen.php

declare(strict_types=1);

namespace App;

use Raphp\Ui\Screen\Screen;
use Raphp\Ui\Screen\ScreenState;
use Raphp\Ui\Widget\Column;
use Raphp\Ui\Widget\Label;
use Raphp\Ui\Widget\TextInput;
use Raphp\Ui\Widget\Widget;

/** @implements Screen<TodoState> */
final class TodoScreen implements Screen
{
    public function initialState(): object
    {
        return new TodoState(); // draft: '', items: []
    }

    public function build(ScreenState $state): Widget
    {
        $now = $state->get();
        $labels = array_map(static fn(string $item): Label => new Label(text: "- {$item}"), $now->items);

        return new Column(padding: 16, gap: 8, children: [
            new TextInput(
                value: $now->draft,
                placeholder: 'Something to do',
                key: 'draft',
                onChange: static fn(string $text) => $state->update(draft: $text),
                onSubmit: static fn(string $text) => trim($text) === ''
                    ? null
                    : $state->update(draft: '', items: [...$state->get()->items, trim($text)]),
            ),
            new Label(text: mb_strlen($now->draft) . ' characters', key: 'length'),
            ...$labels,
        ]);
    }
}
```

The options are `value` (the text, at most 64 KiB of UTF-8), `placeholder` (shown while the text is empty),
`enabled`, `grow` and `key`. Always give a text input a `key`, so it keeps its identity, and the user's typing, when
the widgets around it change ([keys](widgets.md#keys-and-identity)).

## When onChange runs

`onChange(string $text)` is **not** called for every key. It runs with the whole text:

- once the typing has paused for 0.3 seconds;
- at once when the user presses Enter (before `onSubmit`);
- at once when the input loses the focus (the user clicks a button, presses Tab, ...).

So a button next to the input always sees the latest text in the state: the click moves the focus, which runs
`onChange` first. The pause is the application's `textDebounce` option; `textDebounce: 0` calls `onChange` for every
change:

```php
$app = new Application(new Kernel($logger), $shim, $logger, textDebounce: 0.1);
```

## onSubmit

`onSubmit(string $text)` runs when the user presses Enter in the input, after the last `onChange`. Enter is never
part of the text. Use it for "search", "add" or "go":

```php
new TextInput(
    value: $now->path,
    key: 'path',
    onChange: static fn(string $text) => $state->update(path: $text),
    onSubmit: fn(string $text) => $this->scan($state, $text),
),
```

## The user's typing is never overwritten

The user types while your code renders from state that may already be old. A render built from older state never
replaces what the user typed after it: the framework tells the shim which version of the text your state is based
on, and the shim keeps newer typing.

You only have to keep the state in step through `onChange`, as above. Setting `value` from code works as you
expect when the user is not in the middle of typing: clearing the field in `onSubmit`, or a "Clear" button.

> **Warning:** A text you set from code while the user has typed something your `onChange` has not yet received is
> dropped in favour of the typing (the shim refuses it, which is logged at debug level). The user's next `onChange`
> then brings the state back in step with what they see.

## Editing keys

| Keys | Do |
|---|---|
| Left, Right, Home, End | move the caret; with Shift, extend the selection |
| Ctrl+Left, Ctrl+Right | move by a word |
| Backspace, Delete | delete the selection, or one character; with Ctrl, one word |
| Ctrl+A | select all |
| Ctrl+C, Ctrl+X, Ctrl+V | copy, cut, paste |
| Enter | submit |

A click puts the caret where it lands; a double click selects a word; a drag selects. Tab moves the focus to the
next button, checkbox or text input, and an input reached with Tab has all its text selected. Characters such as
accented letters or emoji are always one step for the caret and one press of Backspace.

Real windows support input methods (IME): the text being composed is drawn underlined at the caret, and PHP hears
of it only once it is committed. Which input methods work on which desktop has not been checked yet.

> **Note:** A text input holds one line: line breaks typed or pasted are dropped. There is no multi-line input, no
> undo or redo, no password field and no input mask yet.

## The clipboard

Copy, cut and paste work inside text inputs, handled by the shim. What reaches other applications depends on the
desktop:

| Desktop | Clipboard |
|---|---|
| Wayland | the system clipboard (not yet checked by hand against other applications) |
| X11 | inside the application only: copy and paste work between its own text inputs, not with other applications |
| headless | in the shim's memory |

A paste waits at most half a second for the program that owns the clipboard; one that does not answer makes the
paste paste nothing instead of freezing the window.

> **Note:** PHP cannot read or write the clipboard yet; only the text input keys use it.
