# Handling Events

A widget's handler is a closure you set on it: `onClick` on a button, `onToggle` on a checkbox, `onChange` and
`onSubmit` on a text input. This page covers what a handler may do, how handlers run side by side, and how a
handler calls a worker without freezing the window.

## Handlers

A handler changes the screen's state. The framework renders the window again afterwards:

```php
new Button(
    label: 'Add one',
    key: 'add',
    onClick: static fn() => $state->update(count: $state->get()->count + 1),
),
```

| Widget | Handler | Runs on |
|---|---|---|
| `Button` | `onClick(UiEvent $event)` | a click, or Enter or Space while it has the focus |
| `Checkbox` | `onToggle(bool $checked, UiEvent $event)` | a click; `$checked` is the value the box asks for |
| `TextInput` | `onChange(string $text, UiEvent $event)` | the user changed the text ([when](text-input.md#when-onchange-runs)) |
| `TextInput` | `onSubmit(string $text, UiEvent $event)` | Enter |

The [`UiEvent`](../api/Ui-Event.md#uievent) carries the event's `type`, its raw `fields`, the `window` and the
`widget` as the current render describes it. Most handlers do not need it.

- Read the state with `$state->get()` **inside** the handler, not from the `$now` captured when `build()` ran: other
  handlers may have changed it since.
- An event about a widget that a render has just removed finds nothing and runs nothing. A click that crossed a
  render on its way is harmless.
- A handler that throws does not take the window down. The error is logged with the widget and the event, and the
  application carries on.

## What may run in a handler

Handlers run in the master process, on the same [event loop](event-loop.md) that keeps the window alive. While a
handler computes, nothing else in the master runs.

- **Fine:** changing state, short calculations, awaiting something asynchronous (a worker call, `Raphp\Async\delay()`, an
  HTTP request with Raphp's [HTTP client](http-client.md), reading a file through the [filesystem](filesystem.md)
  service).
- **Not fine:** anything that blocks the process: `sleep()`, `file_get_contents()` of a large file, `exec()`, a
  database query through PDO, a long loop. Send that work to a [worker](calling-workers.md).

A handler may **wait** without blocking: each one runs in a Fiber of its own, so `await`-style calls suspend only
that handler. The window keeps drawing and other handlers keep running.

## Several handlers at once

Handlers run **concurrently**. A second click while the first handler is still waiting starts a second handler at
once. Nothing is dropped or queued for you. If something must not run twice, guard it yourself: disable the button
while the work runs (a disabled button sends no clicks) and check at the top of the handler, because a second
click can arrive before the render that disables the button.

```php
/** @param ScreenState<JobState> $state */
private function start(ScreenState $state): void
{
    if ($state->get()->busy) {
        return; // a second click that arrived before the button was disabled
    }
    $state->update(busy: true, status: 'Counting...');
    try {
        // ... await the work
    } finally {
        $state->update(busy: false);
    }
}
```

## Calling a worker

[`WorkerClient`](../api/Ui.md#workerclient) calls one supervised worker by method name. The call suspends the
handler until the answer comes; progress reports arrive while it waits. This screen starts a count in a worker,
shows its progress, and can cancel it:

```php
<?php // src/JobScreen.php

declare(strict_types=1);

namespace App;

use Raphp\Async\DeferredCancellation;
use Raphp\Error\RequestCancelledException;
use Raphp\Error\RpcException;
use Raphp\Error\WorkerCrashedException;
use Raphp\Ui\Screen\Screen;
use Raphp\Ui\Screen\ScreenState;
use Raphp\Ui\Widget\Button;
use Raphp\Ui\Widget\Column;
use Raphp\Ui\Widget\Label;
use Raphp\Ui\Widget\ProgressBar;
use Raphp\Ui\Widget\Row;
use Raphp\Ui\Widget\Widget;
use Raphp\Ui\WorkerClient;

/** @implements Screen<JobState> */
final class JobScreen implements Screen
{
    private ?DeferredCancellation $job = null;

    public function __construct(private readonly WorkerClient $counter) {}

    public function initialState(): object
    {
        return new JobState(); // busy: false, progress: 0.0, status: 'Ready.'
    }

    public function build(ScreenState $state): Widget
    {
        $now = $state->get();

        return new Column(padding: 16, gap: 8, children: [
            new Row(gap: 8, children: [
                new Button(label: 'Start', key: 'start', enabled: !$now->busy, onClick: fn() => $this->start($state)),
                new Button(label: 'Cancel', key: 'cancel', enabled: $now->busy, onClick: fn() => $this->job?->cancel()),
            ]),
            new ProgressBar(value: $now->progress, key: 'progress'),
            new Label(text: $now->status, key: 'status'),
        ]);
    }

    /** @param ScreenState<JobState> $state */
    private function start(ScreenState $state): void
    {
        if ($state->get()->busy) {
            return;
        }
        $this->job = $job = new DeferredCancellation();
        $state->update(busy: true, progress: 0.0, status: 'Counting...');

        try {
            $result = $this->counter->call(
                'count.to',
                ['to' => 50],
                onProgress: static fn(array $p) => $state->update(progress: $p['done'] / $p['total']),
                cancellation: $job->getCancellation(),
            );
            $state->update(status: "Done: {$result}.");
        } catch (RequestCancelledException) {
            $state->update(status: 'Cancelled.');
        } catch (WorkerCrashedException) {
            $state->update(status: 'The worker crashed. It is being restarted: try again.');
        } catch (RpcException $error) {
            $state->update(status: 'Failed: ' . $error->getMessage());
        } finally {
            $this->job = null;
            $state->update(busy: false);
        }
    }
}
```

In `main.php`, register the worker with the supervisor and give the screen a client for it:

```php
$supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), $logger), $logger);
$phar = Phar::running(false); // non-empty when this runs packed
$supervisor->register(new WorkerDefinition('counter', (new SelfCommand())->resolve($phar !== '' ? $phar : __FILE__)));

$app = new Application(new Kernel($logger), $library->start(['backend' => 'window']), $logger, $supervisor);
$app->open(new JobScreen(new WorkerClient($supervisor, 'counter')), new Window(title: 'Job', width: 360, height: 160));

exit($app->run());
```

`main.php` starts with the worker check and `require`s `worker.php` in a worker
([Defining Workers](workers.md#registering-the-worker-in-the-master)). The worker side, a class whose methods carry
`#[RpcMethod('count.to')]` and may take a `ProgressReporter` and a `Cancellation`, is on [Workers](workers.md). What happens in each case:

- **Progress.** `onProgress` runs as each report arrives, with the report's fields. Keep it quick: update the state
  and let the render do the rest. If it throws, the failure is logged and the call goes on.
- **Cancel.** Cancelling the `DeferredCancellation` makes the call throw `RequestCancelledException` (not
  `Raphp\Async\CancelledException`), and the worker's method sees its `Cancellation` fire.
- **Crash.** If the worker dies during the call, the call throws `WorkerCrashedException`. The supervisor starts a
  new worker; the window never closes, and the next call goes to the new worker.
- **Other failures** are `RpcException`s: the worker's own error, `RequestTimeoutException` when you passed a
  `timeout` (seconds), `WorkerUnavailableException` when no worker is ready. [Errors](errors.md) lists the codes.

`examples/hello-gui` does all of this with a real folder scan, including a button that crashes the worker on
purpose.

## Keeping the window responsive

- Every slow thing goes to a worker; the master only awaits. A worker that computes for a minute costs the window
  nothing.
- Update the state as often as you like: many changes in one loop turn give one render.
- Report progress from the worker at a sensible pace (a few times a second), not for every item.
- [Testing](testing.md#checking-that-the-loop-never-stalls) shows how to measure that the master's loop never
  stalls while work runs.

## Other events: keys, focus, pointer

Widgets have no keyboard, focus or pointer handlers yet. Every event from the shim is published to a PSR-14 event
dispatcher, if you give the application one, as a `UiEvent`. That is how you can listen for keys today:

```php
use Psr\EventDispatcher\EventDispatcherInterface;
use Raphp\Ui\Event\UiEvent;

$events = new class implements EventDispatcherInterface {
    /** @var ?Closure(UiEvent): void */
    public ?Closure $onKey = null;

    public function dispatch(object $event): object
    {
        if ($event instanceof UiEvent && $event->type === 'key.down' && $this->onKey !== null) {
            ($this->onKey)($event);
        }

        return $event;
    }
};

$app = new Application(new Kernel($logger), $shim, $logger, events: $events);
$window = $app->open(new CounterScreen());
$events->onKey = static function (UiEvent $event) use ($app, $window): void {
    if ($event->fields['key'] === 'Escape') {
        $app->close($window);
    }
};
```

A key event's fields are `key` (what it types, or a name such as `Enter`, `Escape`, `ArrowLeft`), `code` (the
physical key, such as `KeyA`), `repeat`, `shift`, `ctrl`, `alt`, `meta` and `target` (the focused widget's id).
Tab is not reported: it moves the focus. A listener runs directly, not in a Fiber of its own; keep it quick, and
start anything that waits with `Raphp\Async\async()`.

The application also publishes `HandlerFailed` to that dispatcher when a handler throws.

### Middleware

`middleware:` takes a list of [`UiMiddleware`](../api/Ui-Event.md#uimiddleware) that wrap every widget handler, like
[HTTP middleware](middleware.md): `process(UiEvent $event, UiHandler $next)` may look at the event, call
`$next->handle($event)`, or stop it by not calling `$next`. Middleware runs inside the handler's Fiber, so it may
wait too.
