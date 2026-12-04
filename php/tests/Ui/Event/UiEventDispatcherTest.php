<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Event;

use Raphp\Async\CancelledException;
use Raphp\Async\DeferredFuture;

use function Raphp\Async\delay;

use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\LogLevel;
use Raphp\Core\Logging\MemoryHandler;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Ui\Batch\RecordingSink;
use Raphp\Ui\Batch\CommandBatcher;
use Raphp\Ui\Event\HandlerFailed;
use Raphp\Ui\Event\UiEvent;
use Raphp\Ui\Event\UiEventDispatcher;
use Raphp\Ui\Event\UiHandler;
use Raphp\Ui\Event\UiMiddleware;
use Raphp\Ui\Ffi\ShimEvent;
use Raphp\Ui\Tree\VirtualTree;
use Raphp\Ui\Tree\WidgetIds;
use Raphp\Ui\Widget\Button;
use Raphp\Ui\Widget\Checkbox;
use Raphp\Ui\Widget\Column;
use Raphp\Ui\Widget\Label;
use Raphp\Ui\Widget\TextInput;
use Raphp\Ui\Widget\Widget;
use RuntimeException;

/**
 * Event dispatch (plan P4.4): events to the handlers of the current render, each handler in a Fiber of its own,
 * through the middleware, inside an error boundary, with every event also published to PSR-14 listeners.
 */
final class UiEventDispatcherTest extends AsyncTestCase
{
    private MemoryHandler $logs;

    private VirtualTree $tree;

    /** @var list<string> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->logs = new MemoryHandler();
        $this->tree = new VirtualTree(1, new WidgetIds());
        $this->calls = [];
    }

    protected function tearDown(): void
    {
        self::assertSame([], $this->loopErrors, 'nothing a handler did reached the loop');
        parent::tearDown();
    }

    public function testAClickRunsTheButtonsHandlerInAFiberOfItsOwnWithTheEvent(): void
    {
        $seen = null;
        $id = $this->show(new Button(label: 'Go', onClick: function (UiEvent $event) use (&$seen): void {
            $seen = $event;
            $this->calls[] = 'click';
        }));
        $dispatcher = $this->dispatcher();

        $dispatcher->dispatch(self::click($id));
        self::assertSame([], $this->calls, 'not run inside dispatch()');
        self::assertSame(1, $dispatcher->running());

        $dispatcher->awaitIdle();
        self::assertSame(['click'], $this->calls);
        self::assertInstanceOf(UiEvent::class, $seen);
        self::assertSame('click', $seen->type);
        self::assertSame($id, $seen->widgetId);
        self::assertSame(1, $seen->window);
        self::assertInstanceOf(Button::class, $seen->widget);
        self::assertSame(0, $dispatcher->running());
    }

    public function testAHandlerThatTakesNoArgumentsIsFine(): void
    {
        $id = $this->show(new Button(onClick: function (): void {
            $this->calls[] = 'no arguments';
        }));
        $dispatcher = $this->dispatcher();

        $dispatcher->dispatch(self::click($id));
        $dispatcher->awaitIdle();

        self::assertSame(['no arguments'], $this->calls);
    }

    public function testAClickOnACheckboxAsksForTheOtherValue(): void
    {
        $values = [];
        $toggle = static function (bool $checked, UiEvent $event) use (&$values): void {
            $values[] = [$checked, $event->type];
        };
        $dispatcher = $this->dispatcher();

        $off = $this->show(new Column(children: [new Checkbox(checked: false, onToggle: $toggle, key: 'x')]), first: true);
        $dispatcher->dispatch(self::click($off));
        $dispatcher->awaitIdle();
        $on = $this->show(new Column(children: [new Checkbox(checked: true, onToggle: $toggle, key: 'x')]), first: true);
        $dispatcher->dispatch(self::click($on));
        $dispatcher->awaitIdle();

        self::assertSame($off, $on, 'the same checkbox');
        self::assertSame([[true, 'click'], [false, 'click']], $values, 'the shim does not change checked: the handler is told what is asked for');
    }

    public function testTextEventsCallChangeAndSubmitWithTheText(): void
    {
        $id = $this->show(new TextInput(
            onChange: function (string $text): void {
                $this->calls[] = "change {$text}";
            },
            onSubmit: function (string $text, UiEvent $event): void {
                $this->calls[] = "submit {$text} rev " . json_encode($event->fields['revision'] ?? null);
            },
        ));
        $dispatcher = $this->dispatcher();

        $dispatcher->dispatch(new ShimEvent('text.changed', ['type' => 'text.changed', 'window' => 1, 'widget' => $id, 'text' => 'Ad', 'revision' => 2, 'caret' => 2, 'anchor' => 2]));
        $dispatcher->dispatch(new ShimEvent('text.submitted', ['type' => 'text.submitted', 'window' => 1, 'widget' => $id, 'text' => 'Ada', 'revision' => 3]));
        $dispatcher->awaitIdle();

        self::assertSame(['change Ad', 'submit Ada rev 3'], $this->calls);
    }

    public function testATextEventWithoutItsTextRunsNothingAndBlamesNoHandler(): void
    {
        $id = $this->show(new TextInput(onChange: function (string $text): void {
            $this->calls[] = $text;
        }));
        $dispatcher = $this->dispatcher();

        $dispatcher->dispatch(new ShimEvent('text.changed', ['type' => 'text.changed', 'window' => 1, 'widget' => $id, 'revision' => 1]));
        $dispatcher->awaitIdle();

        self::assertSame([], $this->calls);
        self::assertFalse($this->logs->hasErrorRecords());
    }

    public function testEventsWithoutAHandlerRunNothingButArePublished(): void
    {
        $listeners = new RecordingListeners();
        $this->show(new Column(children: [new Label(text: 'x'), new TextInput()]));
        [$label, $input] = $this->tree->childIds((int) $this->tree->rootId());
        $dispatcher = $this->dispatcher($listeners);

        $dispatcher->dispatch(self::click($label));
        $dispatcher->dispatch(new ShimEvent('text.changed', ['type' => 'text.changed', 'window' => 1, 'widget' => $input, 'text' => 'a']));
        $dispatcher->dispatch(new ShimEvent('pointer.move', ['type' => 'pointer.move', 'window' => 1, 'x' => 3, 'y' => 4, 'target' => $label]));
        $dispatcher->dispatch(new ShimEvent('window.focus', ['type' => 'window.focus', 'window' => 1, 'focused' => true]));
        self::assertSame(0, $dispatcher->running());

        $published = $listeners->of(UiEvent::class);
        self::assertSame(['click', 'text.changed', 'pointer.move', 'window.focus'], array_map(static fn(UiEvent $event): string => $event->type, $published));
        self::assertSame($label, $published[2]->widgetId, 'a pointer event is about its target');
        self::assertInstanceOf(Label::class, $published[2]->widget);
        self::assertNull($published[3]->widgetId);
    }

    public function testAnEventAboutAWidgetTheRenderNoLongerHasIsIgnored(): void
    {
        $listeners = new RecordingListeners();
        $handler = function (): void {
            $this->calls[] = 'stale';
        };
        $id = $this->show(new Column(children: [new Button(onClick: $handler, key: 'old')]), first: true);
        $this->show(new Column(children: [new Button(onClick: $handler, key: 'new')]), first: true);
        $dispatcher = $this->dispatcher($listeners);

        $dispatcher->dispatch(self::click($id));
        $dispatcher->awaitIdle();

        self::assertSame([], $this->calls);
        self::assertTrue($this->logs->hasDebugThatContains('an event about a widget that is gone is ignored'));
        self::assertNull($listeners->of(UiEvent::class)[0]->widget, 'still published, with no widget');
    }

    public function testTheHandlerIsTheOneOfTheRenderCurrentWhenTheEventIsDispatched(): void
    {
        $screen = fn(string $name): Widget => new Column(children: [new Button(key: 'b', onClick: function () use ($name): void {
            $this->calls[] = $name;
        })]);
        $id = $this->show($screen('first'), first: true);
        $dispatcher = $this->dispatcher();

        $dispatcher->dispatch(self::click($id));
        $this->show($screen('second'), first: true);
        $dispatcher->dispatch(self::click($id));
        $dispatcher->awaitIdle();

        self::assertSame(['first', 'second'], $this->calls, 'each event keeps the handler it was dispatched to, even if it starts after the next render');
    }

    public function testAThrowingHandlerIsContainedLoggedAndPublishedAndTheUiCarriesOn(): void
    {
        $listeners = new RecordingListeners();
        $id = $this->show(new Column(children: [
            new Button(key: 'bad', onClick: static function (): never {
                throw new RuntimeException('the handler broke');
            }),
            new Button(key: 'good', onClick: function (): void {
                $this->calls[] = 'good';
            }),
        ]), first: true);
        [$bad, $good] = $this->tree->childIds((int) $this->tree->rootId());
        $dispatcher = $this->dispatcher($listeners);

        $dispatcher->dispatch(self::click($bad));
        $dispatcher->dispatch(self::click($good));
        $dispatcher->awaitIdle();
        $dispatcher->dispatch(self::click($bad));
        $dispatcher->awaitIdle();

        self::assertSame(['good'], $this->calls);
        $errors = array_values(array_filter($this->logs->getRecords(), static fn($record): bool => $record->level === LogLevel::Error));
        self::assertCount(2, $errors);
        self::assertSame('a UI handler failed', $errors[0]->message);
        self::assertSame(['type' => 'click', 'widget' => $bad, 'handler' => 'click'], array_intersect_key($errors[0]->context, ['type' => 1, 'widget' => 1, 'handler' => 1]));
        self::assertInstanceOf(RuntimeException::class, $errors[0]->context['exception']);
        $failed = $listeners->of(HandlerFailed::class);
        self::assertCount(2, $failed);
        self::assertSame('the handler broke', $failed[0]->error->getMessage());
        self::assertSame('click', $failed[0]->handler);
        self::assertSame($bad, $failed[0]->event->widgetId);
        self::assertGreaterThan(0, $id);
    }

    public function testACancelledHandlerIsOnlyADebugNote(): void
    {
        $id = $this->show(new Button(onClick: static function (): never {
            throw new CancelledException();
        }));
        $dispatcher = $this->dispatcher();

        $dispatcher->dispatch(self::click($id));
        $dispatcher->awaitIdle();

        self::assertFalse($this->logs->hasErrorRecords());
        self::assertTrue($this->logs->hasDebugThatContains('a UI handler was cancelled'));
    }

    public function testABrokenListenerIsLoggedAndTheHandlerStillRuns(): void
    {
        $id = $this->show(new Button(onClick: function (): void {
            $this->calls[] = 'ran';
        }));
        $dispatcher = $this->dispatcher(new RecordingListeners(failing: true));

        $dispatcher->dispatch(self::click($id));
        $dispatcher->awaitIdle();

        self::assertSame(['ran'], $this->calls);
        self::assertTrue($this->logs->hasErrorThatContains('a listener of a UI event failed'));
    }

    public function testMiddlewareRunsInOrderAroundTheHandlerInsideItsFiber(): void
    {
        $id = $this->show(new Button(onClick: function (): void {
            $this->calls[] = 'handler';
        }));
        $dispatcher = $this->dispatcher(middleware: [$this->layer('outer'), $this->layer('inner', suspend: true)]);

        $dispatcher->dispatch(self::click($id));
        self::assertSame([], $this->calls, 'middleware runs in the handler\'s Fiber, not in dispatch()');
        $dispatcher->awaitIdle();

        self::assertSame(['outer before', 'inner before', 'handler', 'inner after', 'outer after'], $this->calls);
    }

    public function testAMiddlewareCanStopTheEvent(): void
    {
        $id = $this->show(new Button(onClick: function (): void {
            $this->calls[] = 'handler';
        }));
        $stop = new class implements UiMiddleware {
            public function process(UiEvent $event, UiHandler $next): void {}
        };
        $dispatcher = $this->dispatcher(middleware: [$this->layer('outer'), $stop]);

        $dispatcher->dispatch(self::click($id));
        $dispatcher->awaitIdle();

        self::assertSame(['outer before', 'outer after'], $this->calls);
    }

    public function testAThrowingMiddlewareIsContainedLikeAHandler(): void
    {
        $id = $this->show(new Button(onClick: function (): void {
            $this->calls[] = 'handler';
        }));
        $broken = new class implements UiMiddleware {
            public function process(UiEvent $event, UiHandler $next): void
            {
                throw new RuntimeException('middleware broke');
            }
        };
        $dispatcher = $this->dispatcher(middleware: [$broken]);

        $dispatcher->dispatch(self::click($id));
        $dispatcher->awaitIdle();

        self::assertSame([], $this->calls);
        self::assertTrue($this->logs->hasErrorThatContains('a UI handler failed'));
    }

    public function testHandlersRunConcurrentlyAndAwaitIdleWaitsForAllOfThem(): void
    {
        $release = new DeferredFuture();
        $id = $this->show(new Button(onClick: function () use ($release): void {
            $this->calls[] = 'start';
            $release->getFuture()->await();
            $this->calls[] = 'end';
        }));
        $dispatcher = $this->dispatcher();

        $dispatcher->dispatch(self::click($id));
        $dispatcher->dispatch(self::click($id));
        delay(0.01);
        self::assertSame(['start', 'start'], $this->calls, 'the second started while the first was suspended');
        self::assertSame(2, $dispatcher->running());

        $release->complete();
        $dispatcher->awaitIdle();
        self::assertSame(['start', 'start', 'end', 'end'], $this->calls);
    }

    public function testAwaitIdleAlsoWaitsForHandlersStartedWhileWaiting(): void
    {
        $dispatcher = $this->dispatcher();
        $id = 0;
        $id = $this->show(new Button(onClick: function () use ($dispatcher, &$id): void {
            $this->calls[] = 'click';
            if (count($this->calls) < 3) {
                delay(0.005);
                $dispatcher->dispatch(self::click($id));
            }
        }));

        $dispatcher->dispatch(self::click($id));
        $dispatcher->awaitIdle();

        self::assertSame(['click', 'click', 'click'], $this->calls);
        self::assertSame(0, $dispatcher->running());
    }

    public function testBatchDoneSettlesTheBatchAndAnErrorIsLoggedWithTheCommandItLeadsBackTo(): void
    {
        $batcher = new CommandBatcher(new RecordingSink(firstId: 4));
        $batcher->queue([['op' => 'widget.set', 'id' => 99, 'props' => ['text' => 'x']]], 'a stale handler');
        $batcher->flush();
        $dispatcher = new UiEventDispatcher($this->tree, new Logger('test', [$this->logs]), batcher: $batcher);

        $dispatcher->dispatch(new ShimEvent('error', ['type' => 'error', 'batch' => 4, 'index' => 0, 'op' => 'widget.set', 'code' => 'unknown_widget', 'message' => 'no widget 99', 'target' => 99]));
        $dispatcher->dispatch(new ShimEvent('batch.done', ['type' => 'batch.done', 'batch' => 4, 'applied' => 0, 'failed' => 1]));

        $warnings = array_values(array_filter($this->logs->getRecords(), static fn($record): bool => $record->level === LogLevel::Warning));
        self::assertCount(1, $warnings);
        self::assertSame('the shim refused a command', $warnings[0]->message);
        self::assertSame([
            'code' => 'unknown_widget',
            'message' => 'no widget 99',
            'batch' => 4,
            'index' => 0,
            'origin' => 'a stale handler',
            'command' => ['op' => 'widget.set', 'id' => 99, 'props' => ['text' => 'x']],
        ], $warnings[0]->context);
        self::assertSame(0, $batcher->unsettled(), 'batch.done settled it');
        self::assertSame(0, $dispatcher->running(), 'an error about widget 99 runs no handler');
    }

    /**
     * Renders `$widget` and returns the id of the widget that gets the events: the root, or its first child.
     */
    private function show(Widget $widget, bool $first = false): int
    {
        $this->tree->render($widget);
        $root = (int) $this->tree->rootId();

        return $first ? $this->tree->childIds($root)[0] : $root;
    }

    /**
     * @param list<UiMiddleware> $middleware
     */
    private function dispatcher(?RecordingListeners $listeners = null, array $middleware = []): UiEventDispatcher
    {
        return new UiEventDispatcher($this->tree, new Logger('test', [$this->logs]), $listeners, $middleware);
    }

    private function layer(string $name, bool $suspend = false): UiMiddleware
    {
        $record = function (string $call): void {
            $this->calls[] = $call;
        };

        return new readonly class ($name, $suspend, $record) implements UiMiddleware {
            /** @param \Closure(string): void $record */
            public function __construct(private string $name, private bool $suspend, private \Closure $record) {}

            public function process(UiEvent $event, UiHandler $next): void
            {
                ($this->record)("{$this->name} before");
                if ($this->suspend) {
                    delay(0.001);
                }
                $next->handle($event);
                ($this->record)("{$this->name} after");
            }
        };
    }

    private static function click(int $widget): ShimEvent
    {
        return new ShimEvent('click', ['type' => 'click', 'window' => 1, 'widget' => $widget, 'button' => 'left', 'x' => 1, 'y' => 1]);
    }
}
