# Event dispatch (PHP), plan P4.4

`Raphp\Ui\Event\UiEventDispatcher` takes the shim's events (`input.md`, `text-input.md`, `shim-commands.md`) and hands them to the widgets' handlers. It finds widgets through a `WidgetLookup` (the `VirtualTree`).

## What happens to each event

1. **Bookkeeping.** `batch.done` settles its batch in the `CommandBatcher` (`batching.md`); an `error` is logged as a warning with the command and origin it leads back to.
2. **Published.** Every event, as a `UiEvent` (type, fields, window, widget id, and the widget as the current render describes it), goes to the PSR-14 dispatcher if one is given. A listener that throws is logged and changes nothing else.
3. **Handled.** An event about a widget (`widget`, or `target` for pointer and key events) finds the widget in the **current** render. An event about a widget that render no longer has finds nothing and runs nothing (R15; logged at debug for `click` and text events). Otherwise:

| Event | Widget | Handler and its arguments |
|---|---|---|
| `click` | `Button` | `onClick(UiEvent $event)` |
| `click` | `Checkbox` | `onToggle(bool $checked, UiEvent $event)`, where `$checked` is the value the box asks for (`!checked`): the shim never changes `checked` itself |
| `text.changed` | `TextInput` | `onChange(string $text, UiEvent $event)`, the whole text |
| `text.submitted` | `TextInput` | `onSubmit(string $text, UiEvent $event)` |

Handlers are typed properties of the widgets, with exactly these signatures, so PHPStan checks an application's handlers. A handler may take fewer arguments (`fn () => ...`); PHP drops the extra ones. The handler used is the one of the render current **when the event is dispatched**, even if the handler only starts after a later render.

## Text commits (P4.6, FRAMEWORK 8.3)

`text.changed` does not call `onChange` at once. The dispatcher keeps the latest change of each input and calls `onChange` once the typing has paused for the debounce (`Application::TEXT_DEBOUNCE`, 0.3 s, my number; 0 calls it for every change), with the latest text. Enter (`text.submitted`) commits the waiting change first, then calls `onSubmit`; the focus moving anywhere else (another widget, or nowhere) commits too. An input removed before its commit commits nothing; otherwise the handler of the render current **at the commit** runs.

When a text is handed to the application, its revision is recorded in `TextRevisions` (whether or not the input has a handler), and the virtual tree sends it as `base_rev` with the input's next `text`. A `stale_text` refusal, which means the user typed after the text the application was told of and the shim kept the newer typing, is logged at debug level only; other refusals stay warnings.

## Concurrency (D65, decided by you on 2026-12-01)

**Every handler runs in a Fiber of its own, started at once.** A second click on a widget whose first handler is still suspended (waiting for a worker, say) starts a second handler, which runs alongside the first. Nothing is dropped, queued or merged. An application that must not do something twice guards against it itself, for example with a `busy` state that disables the button while the work runs (the button's own `enabled` is the guard the shim respects: a disabled button produces no `click`).

Pinned by `DoubleClickGoldenTest` (golden `double-click.json`), the third R15 golden test: two real clicks from the headless shim on a button whose handler suspends; both handlers are running at once; both end when released.

## Middleware

`UiMiddleware::process(UiEvent $event, UiHandler $next)`, shaped like PSR-15 and like the RPC middleware. Layers run in the order given, the first outermost, **inside the handler's Fiber** (a layer may suspend). A layer may stop the event by not calling `$next`. Only events that reach a handler go through the middleware.

## Error boundary

A handler or a middleware that throws is logged at error level (type, widget, handler name, exception), published as `HandlerFailed`, and the UI carries on: other handlers, later events and the loop are unaffected. A `CancelledException` is logged at debug level only. The dispatcher never lets a handler's failure reach the event loop.

## For shutdown and tests

`running()` counts the handlers still running; `awaitIdle()` waits until there are none, including handlers started while it waits.

## Not done

Keyboard shortcuts, focus and pointer handlers on widgets (the events are published, no widget property takes them yet); what to do after the shim refused a command (P4.5).
