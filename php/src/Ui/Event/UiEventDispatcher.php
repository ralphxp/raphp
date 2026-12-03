<?php

declare(strict_types=1);

namespace Raphp\Ui\Event;

use Closure;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

use function Raphp\Async\async;
use function Raphp\Async\awaitAll;

use Raphp\Async\CancelledException;
use Raphp\Async\Future;
use Raphp\Ui\Batch\CommandBatcher;
use Raphp\Ui\Ffi\ShimEvent;
use Raphp\Ui\Tree\TextRevisions;
use Raphp\Ui\Tree\WidgetLookup;
use Raphp\Ui\Widget\Button;
use Raphp\Ui\Widget\Checkbox;
use Raphp\Ui\Widget\TextInput;
use Revolt\EventLoop;
use Throwable;

/**
 * Hands the shim's events to the widgets' handlers (`docs/protocol/event-dispatch.md`).
 *
 * For each event:
 * 1. `batch.done` settles the batch in the batcher; an `error` is logged with the command it leads back to.
 * 2. Every event is published, as a {@see UiEvent}, to the PSR-14 listeners, if there are any.
 * 3. An event that is about a widget finds that widget in the current render; one about a widget the render no
 *    longer has is ignored (R15). If the widget has a handler for the event, the handler runs:
 *    - `click` on a `Button`: `onClick(UiEvent)`;
 *    - `click` on a `Checkbox`: `onToggle(bool $checked, UiEvent)`, the value the box is asking for (the shim does
 *      not change `checked` itself);
 *    - `text.changed`: `onChange(string $text, UiEvent)`; `text.submitted`: `onSubmit(string $text, UiEvent)`.
 *    A handler may take fewer arguments than it is given; PHP drops the extra ones.
 *
 * **Text (P4.6, FRAMEWORK 8.3).** With a debounce, `onChange` runs once the typing has paused that long, with the
 * latest text; Enter (`text.submitted`) and the focus leaving the input commit at once, the change first. When the
 * application is handed a text (`onChange`, `onSubmit`), its revision is recorded in `TextRevisions`, so the next
 * render's `text` for that input carries it as `base_rev` and cannot overwrite what the user typed since. A
 * `stale_text` refusal is that protection working and is logged at debug level only.
 *
 * **Concurrency (D65, your decision):** every handler runs in a Fiber of its own, started at once. A second click on
 * a widget whose first handler is still suspended (awaiting a worker, say) starts a second handler that runs
 * alongside the first; nothing is dropped, queued or merged. An application that must not do a thing twice guards
 * against it itself (a `busy` state that disables the button, for instance).
 *
 * **Error boundary:** a handler, or a middleware around it, that throws is logged at error level (with the event,
 * the widget and the handler), published as {@see HandlerFailed}, and the UI carries on. A cancellation is logged at
 * debug level only. Nothing a handler does can stop the dispatcher.
 */
final class UiEventDispatcher
{
    /** @var array<int, array{event: UiEvent, timer: string}> text changes waiting for their debounce, by widget */
    private array $pendingText = [];

    /** @var array<int, Future<null>> the handlers still running, by a serial number */
    private array $running = [];

    private int $serial = 0;

    /**
     * @param list<UiMiddleware> $middleware outermost first
     * @param ?TextRevisions $revisions records the revision of each text handed to the application (R15 rule 6)
     * @param float $textDebounce seconds of quiet after the last `text.changed` before `onChange` runs; 0 runs it
     *                            for every change
     */
    public function __construct(
        private readonly WidgetLookup $widgets,
        private readonly LoggerInterface $logger,
        private readonly ?EventDispatcherInterface $events = null,
        private readonly array $middleware = [],
        private readonly ?CommandBatcher $batcher = null,
        private readonly ?TextRevisions $revisions = null,
        private readonly float $textDebounce = 0.0,
    ) {}

    public function dispatch(ShimEvent $shimEvent): void
    {
        $fields = $shimEvent->fields;
        $type = $shimEvent->type;

        if ($type === 'batch.done' && is_int($fields['batch'] ?? null)) {
            $this->batcher?->settled($fields['batch']);
        } elseif ($type === 'error') {
            $this->logRefusal($fields);
        }

        $widgetId = self::widgetIdOf($fields);
        $event = new UiEvent(
            $type,
            $fields,
            is_int($fields['window'] ?? null) ? $fields['window'] : null,
            $widgetId,
            $widgetId === null ? null : $this->widgets->widget($widgetId),
        );
        $this->publish($event);

        if ($widgetId !== null && $event->widget === null && self::isForAHandler($type)) {
            // No widget, so no handler below: noted for whoever wonders why a click did nothing.
            $this->logger->debug('an event about a widget that is gone is ignored', ['type' => $type, 'widget' => $widgetId]);
        }

        if ($type === 'text.changed' && $widgetId !== null && $event->widget instanceof TextInput) {
            $this->textChanged($widgetId, $event);

            return;
        }
        if ($type === 'text.submitted' && $widgetId !== null) {
            $this->commitText($widgetId); // the change before the Enter first
        } elseif ($type === 'focus.changed') {
            $this->commitTextExcept($widgetId); // leaving an input commits it
        }

        $this->handOver($event);
    }

    /** Commits every text change still waiting for its debounce, now (for shutdown and tests). */
    public function flushText(): void
    {
        $this->commitTextExcept(null);
    }

    /** How many text inputs have a change waiting for its debounce. */
    public function pendingText(): int
    {
        return count($this->pendingText);
    }

    private function textChanged(int $widget, UiEvent $event): void
    {
        if ($this->textDebounce <= 0) {
            $this->handOver($event);

            return;
        }

        if (isset($this->pendingText[$widget])) {
            EventLoop::cancel($this->pendingText[$widget]['timer']);
        }
        $this->pendingText[$widget] = [
            'event' => $event,
            'timer' => EventLoop::delay($this->textDebounce, fn() => $this->commitText($widget)),
        ];
    }

    private function commitText(int $widget): void
    {
        $pending = $this->pendingText[$widget] ?? null;
        if ($pending === null) {
            return;
        }
        unset($this->pendingText[$widget]);
        EventLoop::cancel($pending['timer']);

        // The input as the render current now has it (its handler may have changed since the typing).
        $event = $pending['event'];
        $this->handOver(new UiEvent($event->type, $event->fields, $event->window, $widget, $this->widgets->widget($widget)));
    }

    private function commitTextExcept(?int $keep): void
    {
        foreach (array_keys($this->pendingText) as $widget) {
            if ($widget !== $keep) {
                $this->commitText($widget);
            }
        }
    }

    /** The application is told: the revision is recorded, then the handler runs, if there is one. */
    private function handOver(UiEvent $event): void
    {
        $revision = $event->fields['revision'] ?? null;
        if ($event->widget instanceof TextInput && $event->widgetId !== null && is_int($revision)) {
            $this->revisions?->committed($event->widgetId, $revision);
        }

        $found = $this->handlerFor($event);
        if ($found !== null) {
            $this->start($event, ...$found);
        }
    }

    /** How many handlers are still running (suspended or about to start). */
    public function running(): int
    {
        return count($this->running);
    }

    /** Waits until no handler is running, including handlers started while waiting (for shutdown and tests). */
    public function awaitIdle(): void
    {
        while ($this->running !== []) {
            awaitAll($this->running);
        }
    }

    /**
     * @param array<string, mixed> $fields
     */
    private static function widgetIdOf(array $fields): ?int
    {
        $id = $fields['widget'] ?? $fields['target'] ?? null;

        return is_int($id) ? $id : null;
    }

    private static function isForAHandler(string $type): bool
    {
        return $type === 'click' || $type === 'text.changed' || $type === 'text.submitted';
    }

    /**
     * The handler this event calls, by name, ready to run with its arguments; null when the widget has none.
     *
     * @return array{string, Closure(): mixed}|null
     */
    private function handlerFor(UiEvent $event): ?array
    {
        $widget = $event->widget;
        $text = $event->fields['text'] ?? null;

        if ($event->type === 'click') {
            if ($widget instanceof Checkbox && $widget->onToggle !== null) {
                $onToggle = $widget->onToggle;

                return ['toggle', static fn(): mixed => $onToggle(!$widget->checked, $event)];
            }
            if ($widget instanceof Button && $widget->onClick !== null) {
                $onClick = $widget->onClick;

                return ['click', static fn(): mixed => $onClick($event)];
            }
        } elseif ($widget instanceof TextInput && is_string($text)) {
            $onText = match ($event->type) {
                'text.changed' => ['change', $widget->onChange],
                'text.submitted' => ['submit', $widget->onSubmit],
                default => [null, null],
            };
            [$name, $handler] = $onText;
            if ($name !== null && $handler !== null) {
                return [$name, static fn(): mixed => $handler($text, $event)];
            }
        }

        return null;
    }

    /**
     * @param Closure(): mixed $call the handler with its arguments
     */
    private function start(UiEvent $event, string $name, Closure $call): void
    {
        $serial = ++$this->serial;
        $pipeline = $this->pipeline(0, static function () use ($call): void {
            $call();
        });

        $this->running[$serial] = async(function () use ($serial, $event, $name, $pipeline): null {
            try {
                $pipeline->handle($event);
            } catch (CancelledException $cancelled) {
                $this->logger->debug('a UI handler was cancelled', ['type' => $event->type, 'widget' => $event->widgetId, 'handler' => $name]);
            } catch (Throwable $error) {
                $this->logger->error('a UI handler failed', ['type' => $event->type, 'widget' => $event->widgetId, 'handler' => $name, 'exception' => $error]);
                $this->publish(new HandlerFailed($event, $name, $error));
            } finally {
                unset($this->running[$serial]);
            }

            return null;
        });
    }

    /**
     * The middleware from `$layer` inwards, ending with the handler.
     *
     * @param Closure(): void $handler
     */
    private function pipeline(int $layer, Closure $handler): UiHandler
    {
        $middleware = $this->middleware[$layer] ?? null;
        if ($middleware === null) {
            return new readonly class ($handler) implements UiHandler {
                /** @param Closure(): void $handler */
                public function __construct(private Closure $handler) {}

                public function handle(UiEvent $event): void
                {
                    ($this->handler)();
                }
            };
        }

        $next = $this->pipeline($layer + 1, $handler);

        return new readonly class ($middleware, $next) implements UiHandler {
            public function __construct(private UiMiddleware $middleware, private UiHandler $next) {}

            public function handle(UiEvent $event): void
            {
                $this->middleware->process($event, $this->next);
            }
        };
    }

    private function publish(object $event): void
    {
        if ($this->events === null) {
            return;
        }

        try {
            $this->events->dispatch($event);
        } catch (Throwable $error) {
            $this->logger->error('a listener of a UI event failed', ['event' => $event::class, 'exception' => $error]);
        }
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function logRefusal(array $fields): void
    {
        $batch = $fields['batch'] ?? null;
        $index = $fields['index'] ?? null;
        $sent = is_int($batch) && is_int($index) ? $this->batcher?->sent($batch, $index) : null;
        // A stale text is the protection of R15 rule 6 working: the user's newer typing was kept.
        $level = ($fields['code'] ?? null) === 'stale_text' ? LogLevel::DEBUG : LogLevel::WARNING;
        $this->logger->log($level, 'the shim refused a command', [
            'code' => $fields['code'] ?? null,
            'message' => $fields['message'] ?? null,
            'batch' => $batch,
            'index' => $index,
            'origin' => $sent?->origin,
            'command' => $sent?->command,
        ]);
    }
}
