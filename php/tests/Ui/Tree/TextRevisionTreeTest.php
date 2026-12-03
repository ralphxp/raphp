<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Tree;

use PHPUnit\Framework\TestCase;
use Raphp\Ui\Tree\TextRevisions;
use Raphp\Ui\Tree\VirtualTree;
use Raphp\Ui\Tree\WidgetIds;
use Raphp\Ui\Widget\Column;
use Raphp\Ui\Widget\Label;
use Raphp\Ui\Widget\TextInput;
use Raphp\Ui\Widget\Widget;

/**
 * A text input's new `text` carries `base_rev` (plan P4.6, R15 rule 6), alone in its command.
 */
final class TextRevisionTreeTest extends TestCase
{
    public function testANewTextCarriesTheRevisionTheApplicationWasToldAbout(): void
    {
        $revisions = new TextRevisions();
        $tree = new VirtualTree(1, new WidgetIds(), $revisions);
        $tree->render(self::screen('a'));
        $input = $tree->childIds((int) $tree->rootId())[0];

        self::assertSame([['op' => 'widget.set', 'id' => $input, 'props' => ['text' => 'b'], 'base_rev' => 0]], $tree->render(self::screen('b')), 'told of no typing: 0');

        $revisions->committed($input, 4);
        self::assertSame([['op' => 'widget.set', 'id' => $input, 'props' => ['text' => 'c'], 'base_rev' => 4]], $tree->render(self::screen('c')));
        self::assertSame([], $tree->render(self::screen('c')), 'no new text, nothing sent, whatever the user typed');
    }

    public function testTheTextGoesAloneSoARefusalCannotTakeOtherPropertiesWithIt(): void
    {
        $revisions = new TextRevisions();
        $tree = new VirtualTree(1, new WidgetIds(), $revisions);
        $tree->render(self::screen('a'));
        $input = $tree->childIds((int) $tree->rootId())[0];
        $revisions->committed($input, 2);

        self::assertSame([
            ['op' => 'widget.set', 'id' => $input, 'props' => ['enabled' => false]],
            ['op' => 'widget.set', 'id' => $input, 'props' => ['text' => 'b'], 'base_rev' => 2],
        ], $tree->render(self::screen('b', enabled: false)));
        self::assertSame([['op' => 'widget.set', 'id' => $input, 'props' => ['enabled' => true]]], $tree->render(self::screen('b')), 'no text, no base_rev');
    }

    public function testOnlyATextInputsTextCarriesIt(): void
    {
        $tree = new VirtualTree(1, new WidgetIds(), new TextRevisions());
        $tree->render(new Column(children: [new Label(text: 'a')]));

        $commands = $tree->render(new Column(children: [new Label(text: 'b')]));

        self::assertSame([['op' => 'widget.set', 'id' => 2, 'props' => ['text' => 'b']]], $commands);
    }

    public function testWithoutRevisionsTheTextIsSentAsBefore(): void
    {
        $tree = new VirtualTree(1, new WidgetIds());
        $tree->render(self::screen('a'));

        self::assertSame([['op' => 'widget.set', 'id' => 2, 'props' => ['text' => 'b', 'enabled' => false]]], $tree->render(self::screen('b', enabled: false)));
    }

    public function testARemovedInputsRevisionIsForgotten(): void
    {
        $revisions = new TextRevisions();
        $tree = new VirtualTree(1, new WidgetIds(), $revisions);
        $tree->render(self::screen('a'));
        $revisions->committed(2, 5);

        $tree->render(new Column());

        self::assertSame(0, $revisions->baseOf(2));
    }

    public function testARevisionNeverGoesBack(): void
    {
        $revisions = new TextRevisions();
        $revisions->committed(1, 5);
        $revisions->committed(1, 3);

        self::assertSame(5, $revisions->baseOf(1));
        self::assertSame(0, $revisions->baseOf(2));
    }

    private static function screen(string $text, bool $enabled = true): Widget
    {
        return new Column(children: [new TextInput(value: $text, enabled: $enabled)]);
    }
}
