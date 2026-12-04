<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Event;

use function Raphp\Async\delay;

use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\MemoryHandler;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Ui\Event\UiEventDispatcher;
use Raphp\Ui\Ffi\ShimEvent;
use Raphp\Ui\Tree\TextRevisions;
use Raphp\Ui\Tree\VirtualTree;
use Raphp\Ui\Tree\WidgetIds;
use Raphp\Ui\Widget\Column;
use Raphp\Ui\Widget\TextInput;
use Revolt\EventLoop;

/**
 * Debounced text commits (plan P4.6, FRAMEWORK 8.3): `onChange` once the typing pauses, with the latest text; Enter
 * and leaving the input commit at once; the revision is recorded when the application is told, not before.
 */
final class TextCommitTest extends AsyncTestCase
{
    private const float DEBOUNCE = 0.05;

    private VirtualTree $tree;

    private TextRevisions $revisions;

    /** @var list<string> */
    private array $calls = [];

    private int $first = 0;

    private int $second = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->revisions = new TextRevisions();
        $this->tree = new VirtualTree(1, new WidgetIds(), $this->revisions);
        $this->calls = [];
        $this->tree->render(new Column(children: [$this->input('first'), $this->input('second')]));
        [$this->first, $this->second] = $this->tree->childIds((int) $this->tree->rootId());
    }

    protected function tearDown(): void
    {
        self::assertSame([], $this->loopErrors);
        parent::tearDown();
    }

    public function testChangesWithinTheDebounceCommitOnceWithTheLatestText(): void
    {
        $dispatcher = $this->dispatcher();

        $dispatcher->dispatch($this->changed($this->first, 'a', 1));
        $dispatcher->dispatch($this->changed($this->first, 'ab', 2));
        $dispatcher->dispatch($this->changed($this->first, 'abc', 3));
        delay(self::DEBOUNCE / 2);
        self::assertSame([], $this->calls, 'still typing');
        self::assertSame(0, $this->revisions->baseOf($this->first), 'not told yet, so not recorded');
        self::assertSame(1, $dispatcher->pendingText());

        delay(self::DEBOUNCE * 2);
        $dispatcher->awaitIdle();
        self::assertSame(['first change abc'], $this->calls);
        self::assertSame(3, $this->revisions->baseOf($this->first));
        self::assertSame(0, $dispatcher->pendingText());
    }

    public function testTheDebounceCountsFromTheLatestChange(): void
    {
        $dispatcher = $this->dispatcher();

        $dispatcher->dispatch($this->changed($this->first, 'a', 1));
        delay(self::DEBOUNCE * 0.6);
        $dispatcher->dispatch($this->changed($this->first, 'ab', 2));
        delay(self::DEBOUNCE * 0.6); // past the first change's debounce, not the second's
        $dispatcher->awaitIdle();
        self::assertSame([], $this->calls, 'the first change\'s timer was cancelled');

        delay(self::DEBOUNCE);
        $dispatcher->awaitIdle();
        self::assertSame(['first change ab'], $this->calls);
    }

    public function testEachPauseCommits(): void
    {
        $dispatcher = $this->dispatcher();

        $dispatcher->dispatch($this->changed($this->first, 'a', 1));
        delay(self::DEBOUNCE * 2);
        $dispatcher->dispatch($this->changed($this->first, 'ab', 2));
        delay(self::DEBOUNCE * 2);
        $dispatcher->awaitIdle();

        self::assertSame(['first change a', 'first change ab'], $this->calls);
    }

    public function testEnterCommitsTheChangeFirstThenSubmits(): void
    {
        $dispatcher = $this->dispatcher();

        $watchers = count(EventLoop::getIdentifiers());
        $dispatcher->dispatch($this->changed($this->first, 'ada', 3));
        $dispatcher->dispatch(new ShimEvent('text.submitted', ['type' => 'text.submitted', 'window' => 1, 'widget' => $this->first, 'text' => 'ada', 'revision' => 3]));
        $dispatcher->awaitIdle();
        self::assertCount($watchers, EventLoop::getIdentifiers(), 'the debounce timer went with the commit');
        $dispatcher->awaitIdle();

        self::assertSame(['first change ada', 'first submit ada'], $this->calls);
        self::assertSame(3, $this->revisions->baseOf($this->first));
        delay(self::DEBOUNCE * 2);
        self::assertSame(['first change ada', 'first submit ada'], $this->calls, 'the debounce does not commit it again');
    }

    public function testLeavingTheInputCommitsItButMovingIntoItDoesNot(): void
    {
        $dispatcher = $this->dispatcher();

        $dispatcher->dispatch($this->changed($this->first, 'x', 1));
        $dispatcher->dispatch(new ShimEvent('focus.changed', ['type' => 'focus.changed', 'window' => 1, 'widget' => $this->first]));
        $dispatcher->awaitIdle();
        self::assertSame([], $this->calls, 'the focus is still on it');

        $dispatcher->dispatch(new ShimEvent('focus.changed', ['type' => 'focus.changed', 'window' => 1, 'widget' => $this->second]));
        $dispatcher->awaitIdle();
        self::assertSame(['first change x'], $this->calls);

        $dispatcher->dispatch($this->changed($this->second, 'y', 1));
        $dispatcher->dispatch(new ShimEvent('focus.changed', ['type' => 'focus.changed', 'window' => 1, 'widget' => null]));
        $dispatcher->awaitIdle();
        self::assertSame(['first change x', 'second change y'], $this->calls, 'the focus going nowhere commits too');
    }

    public function testEachInputHasItsOwnDebounce(): void
    {
        $dispatcher = $this->dispatcher();

        $dispatcher->dispatch($this->changed($this->first, 'a', 1));
        $dispatcher->dispatch($this->changed($this->second, 'b', 1));
        self::assertSame(2, $dispatcher->pendingText());
        delay(self::DEBOUNCE * 2);
        $dispatcher->awaitIdle();

        self::assertEqualsCanonicalizing(['first change a', 'second change b'], $this->calls);
    }

    public function testAnInputRemovedBeforeItsCommitCommitsNothing(): void
    {
        $dispatcher = $this->dispatcher();

        $dispatcher->dispatch($this->changed($this->first, 'gone', 1));
        $this->tree->render(new Column(children: [$this->input('second')]));
        delay(self::DEBOUNCE * 2);
        $dispatcher->awaitIdle();

        self::assertSame([], $this->calls);
    }

    public function testTheHandlerOfTheRenderCurrentAtTheCommitRuns(): void
    {
        $dispatcher = $this->dispatcher();

        $dispatcher->dispatch($this->changed($this->first, 'v', 1));
        $this->tree->render(new Column(children: [$this->input('renamed'), $this->input('second')]));
        delay(self::DEBOUNCE * 2);
        $dispatcher->awaitIdle();

        self::assertSame(['renamed change v'], $this->calls);
    }

    public function testFlushTextCommitsEverythingWaiting(): void
    {
        $dispatcher = $this->dispatcher();
        $dispatcher->dispatch($this->changed($this->first, 'a', 1));
        $dispatcher->dispatch($this->changed($this->second, 'b', 2));

        $dispatcher->flushText();
        $dispatcher->awaitIdle();

        self::assertEqualsCanonicalizing(['first change a', 'second change b'], $this->calls);
        self::assertSame(0, $dispatcher->pendingText());
    }

    public function testWithNoDebounceEveryChangeCommits(): void
    {
        $dispatcher = $this->dispatcher(debounce: 0);

        $dispatcher->dispatch($this->changed($this->first, 'a', 1));
        $dispatcher->dispatch($this->changed($this->first, 'ab', 2));
        self::assertSame(2, $this->revisions->baseOf($this->first), 'recorded at once');
        $dispatcher->awaitIdle();

        self::assertSame(['first change a', 'first change ab'], $this->calls);
    }

    public function testARevisionIsRecordedEvenWhenTheInputHasNoHandler(): void
    {
        $this->tree->render(new Column(children: [new TextInput(key: 'first'), $this->input('second')]));
        $dispatcher = $this->dispatcher(debounce: 0);

        $dispatcher->dispatch($this->changed($this->first, 'q', 7));

        self::assertSame(7, $this->revisions->baseOf($this->first), 'a value the application sets later is based on what it has let pass');
    }

    public function testAStaleTextRefusalIsOnlyADebugNote(): void
    {
        $logs = new MemoryHandler();
        $dispatcher = new UiEventDispatcher($this->tree, new Logger('test', [$logs]));

        $dispatcher->dispatch(new ShimEvent('error', ['type' => 'error', 'batch' => 1, 'index' => 0, 'code' => 'stale_text', 'message' => 'typed since']));
        $dispatcher->dispatch(new ShimEvent('error', ['type' => 'error', 'batch' => 1, 'index' => 1, 'code' => 'unknown_widget', 'message' => 'no']));

        $levels = array_map(static fn($record): string => $record->level->name() . ' ' . json_encode($record->context['code']), $logs->getRecords());
        self::assertSame(['DEBUG "stale_text"', 'WARNING "unknown_widget"'], $levels, 'other refusals stay warnings');
    }

    private function dispatcher(float $debounce = self::DEBOUNCE): UiEventDispatcher
    {
        return new UiEventDispatcher($this->tree, new Logger('test', [new MemoryHandler()]), revisions: $this->revisions, textDebounce: $debounce);
    }

    private function input(string $name): TextInput
    {
        return new TextInput(
            key: $name === 'renamed' ? 'first' : $name,
            onChange: function (string $text) use ($name): void {
                $this->calls[] = "{$name} change {$text}";
            },
            onSubmit: function (string $text) use ($name): void {
                $this->calls[] = "{$name} submit {$text}";
            },
        );
    }

    private function changed(int $widget, string $text, int $revision): ShimEvent
    {
        return new ShimEvent('text.changed', ['type' => 'text.changed', 'window' => 1, 'widget' => $widget, 'text' => $text, 'revision' => $revision, 'caret' => strlen($text), 'anchor' => strlen($text)]);
    }
}
