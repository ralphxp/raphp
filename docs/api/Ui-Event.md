# `Raphp\Ui\Event`

Generated from the code; do not edit by hand ([index](README.md)).

## HandlerFailed

`final readonly class Raphp\Ui\Event\HandlerFailed`

Published to PSR-14 listeners when a widget's handler (or a middleware around it) threw. The failure has also
been logged, and the UI carries on.

### HandlerFailed::__construct()

```php
public function __construct(public Raphp\Ui\Event\UiEvent $event, public string $handler, public Throwable $error)
```

## UiEvent

`final readonly class Raphp\Ui\Event\UiEvent`

One event from the shim, as the UI framework hands it to handlers, middleware and PSR-14 listeners.

`widgetId` is the widget the event is about (`widget`, or `target` for pointer and key events); `widget` is that
widget **as the render current when the event was dispatched** described it, or null when the event is about no
widget or about one that render no longer has (R15).

### UiEvent::__construct()

```php
public function __construct(
    public string $type,
    public array $fields,
    public ?int $window = NULL,
    public ?int $widgetId = NULL,
    public ?Raphp\Ui\Widget\Widget $widget = NULL,
)
```

- `@param` array<string, mixed> $fields every field of the shim's event, `type` included

## UiEventDispatcher

`final class Raphp\Ui\Event\UiEventDispatcher`

Hands the shim's events to the widgets' handlers (`docs/protocol/event-dispatch.md`).

For each event:
1. `batch.done` settles the batch in the batcher; an `error` is logged with the command it leads back to.
2. Every event is published, as a `UiEvent`, to the PSR-14 listeners, if there are any.
3. An event that is about a widget finds that widget in the current render; one about a widget the render no
   longer has is ignored (R15). If the widget has a handler for the event, the handler runs:
   - `click` on a `Button`: `onClick(UiEvent)`;
   - `click` on a `Checkbox`: `onToggle(bool $checked, UiEvent)`, the value the box is asking for (the shim does
     not change `checked` itself);
   - `text.changed`: `onChange(string $text, UiEvent)`; `text.submitted`: `onSubmit(string $text, UiEvent)`.
   A handler may take fewer arguments than it is given; PHP drops the extra ones.

**Text (P4.6, FRAMEWORK 8.3).** With a debounce, `onChange` runs once the typing has paused that long, with the
latest text; Enter (`text.submitted`) and the focus leaving the input commit at once, the change first. When the
application is handed a text (`onChange`, `onSubmit`), its revision is recorded in `TextRevisions`, so the next
render's `text` for that input carries it as `base_rev` and cannot overwrite what the user typed since. A
`stale_text` refusal is that protection working and is logged at debug level only.

**Concurrency (D65, your decision):** every handler runs in a Fiber of its own, started at once. A second click on
a widget whose first handler is still suspended (awaiting a worker, say) starts a second handler that runs
alongside the first; nothing is dropped, queued or merged. An application that must not do a thing twice guards
against it itself (a `busy` state that disables the button, for instance).

**Error boundary:** a handler, or a middleware around it, that throws is logged at error level (with the event,
the widget and the handler), published as `HandlerFailed`, and the UI carries on. A cancellation is logged at
debug level only. Nothing a handler does can stop the dispatcher.

### UiEventDispatcher::__construct()

```php
public function __construct(
    private readonly Raphp\Ui\Tree\WidgetLookup $widgets,
    private readonly Psr\Log\LoggerInterface $logger,
    private readonly ?Psr\EventDispatcher\EventDispatcherInterface $events = NULL,
    private readonly array $middleware = [],
    private readonly ?Raphp\Ui\Batch\CommandBatcher $batcher = NULL,
    private readonly ?Raphp\Ui\Tree\TextRevisions $revisions = NULL,
    private readonly float $textDebounce = 0.0,
)
```

- `@param` list<UiMiddleware> $middleware outermost first
- `@param` ?TextRevisions $revisions records the revision of each text handed to the application (R15 rule 6)
- `@param` float $textDebounce seconds of quiet after the last `text.changed` before `onChange` runs; 0 runs it for every change

### UiEventDispatcher::dispatch()

```php
public function dispatch(Raphp\Ui\Ffi\ShimEvent $shimEvent): void
```

### UiEventDispatcher::flushText()

```php
public function flushText(): void
```

Commits every text change still waiting for its debounce, now (for shutdown and tests).

### UiEventDispatcher::pendingText()

```php
public function pendingText(): int
```

How many text inputs have a change waiting for its debounce.

### UiEventDispatcher::running()

```php
public function running(): int
```

How many handlers are still running (suspended or about to start).

### UiEventDispatcher::awaitIdle()

```php
public function awaitIdle(): void
```

Waits until no handler is running, including handlers started while waiting (for shutdown and tests).

## UiHandler

`interface Raphp\Ui\Event\UiHandler`

The rest of the pipeline, as a middleware sees it: the next middleware, and at the end the widget's handler.

### UiHandler::handle()

```php
abstract public function handle(Raphp\Ui\Event\UiEvent $event): void
```

## UiMiddleware

`interface Raphp\Ui\Event\UiMiddleware`

One layer around a widget's handler, shaped like PSR-15 and like the RPC middleware (FRAMEWORK 4.8): it may look
at the event, pass it on with `$next->handle()`, or stop it by not calling `$next`. Layers run in registration
order, the first outermost, inside the handler's own Fiber, so a layer may suspend (await) too.

### UiMiddleware::process()

```php
abstract public function process(Raphp\Ui\Event\UiEvent $event, Raphp\Ui\Event\UiHandler $next): void
```
