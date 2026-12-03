<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Tree;

use PHPUnit\Framework\TestCase;
use Raphp\Ui\Event\UiEvent;
use Raphp\Ui\Tree\VirtualTree;
use Raphp\Ui\Tree\WidgetIds;
use Raphp\Ui\Widget\Button;
use Raphp\Ui\Widget\Column;
use Raphp\Ui\Widget\Label;
use Raphp\Ui\Widget\ProgressBar;
use Raphp\Ui\Widget\Row;
use Raphp\Ui\Widget\ScrollView;
use Raphp\Ui\Widget\TextInput;
use Raphp\Ui\Widget\Widget;

/**
 * The commands the virtual tree sends for each kind of change (plan P4.2), pinned byte for byte in `golden/`.
 *
 * Each golden file is the list of batches of a sequence of renders, written as the shim reads them. The files were
 * written by this test (`RAPHP_UPDATE_GOLDEN=1`) and then read and checked by hand; they are not regenerated to make
 * a failing test pass.
 */
final class VirtualTreeGoldenTest extends TestCase
{
    private const int WINDOW = 1;

    public function testFirstRenderCreatesEveryWidgetAttachesItAndSetsTheRoot(): void
    {
        $this->assertGolden('first-render', [
            new Column(gap: 8, children: [new Label(text: 'Hello'), new Row(children: [new Button(label: 'Ok'), new Button(label: 'Cancel')])]),
        ]);
    }

    public function testTheSameWidgetsAgainSendNothing(): void
    {
        $screen = static fn(): Widget => new Column(children: [new Label(text: 'a'), new TextInput(value: 'b', key: 'name'), new ProgressBar(value: 0.5)]);

        $this->assertGolden('no-op', [$screen(), $screen(), $screen()]);
    }

    public function testAChangedPropertySendsOneSetWithOnlyWhatChanged(): void
    {
        $this->assertGolden('prop-change', [
            new Column(children: [new Label(text: 'Scanning'), new ProgressBar(value: 0.1), new Button(label: 'Cancel')]),
            new Column(children: [new Label(text: 'Scanning'), new ProgressBar(value: 0.6), new Button(label: 'Cancel', enabled: false)]),
            new Column(gap: 4, children: [new Label(text: 'Done'), new ProgressBar(value: 1), new Button(label: 'Cancel', enabled: false)]),
        ]);
    }

    public function testInsertingAKeyedChildInTheMiddleCreatesOnlyIt(): void
    {
        $this->assertGolden('insert-keyed', [
            new Column(children: [new Label(text: 'a', key: 'a'), new Label(text: 'c', key: 'c')]),
            new Column(children: [new Label(text: 'a', key: 'a'), new Label(text: 'b', key: 'b'), new Label(text: 'c', key: 'c')]),
        ]);
    }

    public function testAChildLeftOutAndBroughtBackIsANewWidget(): void
    {
        $screen = static fn(bool $busy): Widget => new Column(children: [
            new Button(label: 'Scan'),
            $busy ? new ProgressBar(value: 0.5, key: 'progress') : null,
            new Label(text: 'result'),
        ]);

        $this->assertGolden('insert-remove-optional', [$screen(false), $screen(true), $screen(false), $screen(true)]);
    }

    public function testRemovingASubtreeIsOneDestroy(): void
    {
        $this->assertGolden('remove-subtree', [
            new Column(children: [
                new Label(text: 'keep', key: 'keep'),
                new Row(key: 'gone', children: [new Button(label: 'x'), new Button(label: 'y'), new Column(children: [new Label(text: 'deep')])]),
            ]),
            new Column(children: [new Label(text: 'keep', key: 'keep')]),
        ]);
    }

    public function testReorderingMovesOnlyWhatIsOutOfPlace(): void
    {
        $list = static fn(string ...$keys): Widget => new Column(children: array_map(static fn(string $key): Widget => new Label(text: $key, key: $key), $keys));

        $this->assertGolden('reorder', [
            $list('a', 'b', 'c', 'd', 'e'),
            $list('a', 'c', 'd', 'e', 'b'), // one moved to the end: one move
            $list('e', 'd', 'c', 'b', 'a'), // reversed from a c d e b: three moves, c and b stay (the longest run in order)
            $list('e', 'x', 'c', 'a'), // two removed, one new, nothing moved (e c a are already in order)
        ]);
    }

    public function testUnkeyedChildrenAreMatchedByTheirPositionAmongUnkeyedSiblings(): void
    {
        $this->assertGolden('unkeyed-position', [
            new Column(children: [new Label(text: 'one'), new Label(text: 'two')]),
            new Column(children: [new Button(label: 'new first', key: 'first'), new Label(text: 'one'), new Label(text: 'two')]),
            new Column(children: [new Label(text: 'two')]),
        ]);
    }

    public function testAnotherTypeAtTheSamePlaceIsReplaced(): void
    {
        $this->assertGolden('replace-type', [
            new Column(children: [new Label(text: 'x'), new Label(text: 'status', key: 's')]),
            new Column(children: [new Button(label: 'x'), new ProgressBar(value: 0.5, key: 's')]),
        ]);
    }

    public function testAnotherKeyIsAnotherWidget(): void
    {
        $this->assertGolden('key-change', [
            new Column(children: [new TextInput(value: 'Ada', key: 'user-1')]),
            new Column(children: [new TextInput(value: 'Ada', key: 'user-2')]),
        ]);
    }

    public function testANewRootTypeReplacesTheWholeTree(): void
    {
        $this->assertGolden('replace-root', [
            new Column(children: [new Label(text: 'a')]),
            new Row(children: [new Label(text: 'a')]),
        ]);
    }

    public function testANewRootKeyReplacesTheWholeTreeLikeAnyOtherWidget(): void
    {
        $this->assertGolden('root-key-change', [
            new Column(key: 'page-1', children: [new Label(text: 'a')]),
            new Column(key: 'page-1', children: [new Label(text: 'b')]),
            new Column(key: 'page-2', children: [new Label(text: 'b')]),
        ]);
    }

    public function testAScrollViewsChildCanBeSwapped(): void
    {
        $this->assertGolden('scroll-child', [
            new ScrollView(grow: 1, child: new Column(key: 'list', children: [new Label(text: '1')])),
            new ScrollView(grow: 1, child: new Column(key: 'other', children: [new Label(text: '2')])),
            new ScrollView(grow: 1),
            new ScrollView(grow: 1, child: new Label(text: 'empty')),
        ]);
    }

    /**
     * R15, the first of its three golden tests: a click the user made on a widget just before a render removed it.
     *
     * The shim's contract (`shim-commands.md`, rules 3 and 4): that click arrives before the batch's `batch.done`,
     * no event about the widget comes after its destroy, and ids are never reused. So the event names an id the
     * tree no longer has: it finds no widget and no handler, and is ignored. A new widget in the same place gets a
     * new id, so the late click can never reach it.
     */
    public function testALateEventForARemovedWidgetFindsNothingAndCannotReachItsSuccessor(): void
    {
        $tree = new VirtualTree(self::WINDOW, new WidgetIds());
        $clicked = [];
        $screen = static function (string $label) use (&$clicked): Widget {
            return new Column(children: [
                new Button(label: $label, key: $label, onClick: static function () use (&$clicked, $label): void {
                    $clicked[] = $label;
                }),
            ]);
        };

        $batches = [$tree->render($screen('Delete'))];
        $deleteId = $tree->childIds((int) $tree->rootId())[0];
        self::assertSame('Delete', self::label($tree->widget($deleteId)));

        $batches[] = $tree->render($screen('Undo'));
        $undoId = $tree->childIds((int) $tree->rootId())[0];
        $this->assertSameAsGolden('r15-late-event', $batches);

        // The user clicked "Delete" before the second batch took effect; the event is read after the render.
        $late = ['type' => 'click', 'id' => $deleteId];
        $widget = $tree->widget($late['id']);
        self::assertNull($widget, 'the removed widget is not found');
        self::assertNotSame($deleteId, $undoId, 'its successor has a new id');
        self::assertGreaterThan($deleteId, $undoId);

        // And the successor's own click still works.
        $undo = $tree->widget($undoId);
        self::assertInstanceOf(Button::class, $undo);
        self::assertNotNull($undo->onClick);
        ($undo->onClick)(new UiEvent('click', ['type' => 'click', 'widget' => $undoId], 1, $undoId, $undo));
        self::assertSame(['Undo'], $clicked);
    }

    public function testClearDestroysTheRootAndForgetsEveryWidget(): void
    {
        $tree = new VirtualTree(self::WINDOW, new WidgetIds());
        $tree->render(new Column(children: [new Label(text: 'a'), new Label(text: 'b')]));

        $batches = [$tree->clear(), $tree->clear()];

        $this->assertSameAsGolden('clear', $batches);
        self::assertSame(0, $tree->size());
        self::assertNull($tree->rootId());
        self::assertNull($tree->widget(1));
    }

    /**
     * @param list<Widget> $renders
     */
    private function assertGolden(string $name, array $renders): void
    {
        $tree = new VirtualTree(self::WINDOW, new WidgetIds());
        $batches = array_map($tree->render(...), $renders);

        $this->assertSameAsGolden($name, $batches);
    }

    /**
     * @param list<list<array<string, mixed>>> $batches
     */
    private function assertSameAsGolden(string $name, array $batches): void
    {
        $actual = json_encode($batches, JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        $file = __DIR__ . "/golden/{$name}.json";
        if (getenv('RAPHP_UPDATE_GOLDEN') === '1') {
            file_put_contents($file, $actual);
        }

        self::assertFileExists($file);
        self::assertSame(file_get_contents($file), $actual, "golden/{$name}.json");
    }

    private static function label(?Widget $widget): ?string
    {
        return $widget instanceof Button ? $widget->label : null;
    }
}
