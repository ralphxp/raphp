<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Widget;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Raphp\Ui\Widget\Button;
use Raphp\Ui\Widget\Canvas;
use Raphp\Ui\Widget\Checkbox;
use Raphp\Ui\Widget\Column;
use Raphp\Ui\Widget\InvalidWidgetException;
use Raphp\Ui\Widget\Label;
use Raphp\Ui\Widget\ProgressBar;
use Raphp\Ui\Widget\Role;
use Raphp\Ui\Widget\Row;
use Raphp\Ui\Widget\ScrollView;
use Raphp\Ui\Widget\TextInput;
use Raphp\Ui\Widget\Widget;

/**
 * The widget value objects (plan P4.1): what each one tells the virtual tree, and every value it refuses.
 */
final class WidgetTest extends TestCase
{
    /**
     * @return iterable<string, array{Widget, string, Role, array<string, mixed>}>
     */
    public static function defaults(): iterable
    {
        yield 'column' => [new Column(), 'column', Role::Group, ['gap' => 0.0, 'padding' => 0.0, 'grow' => 0.0]];
        yield 'row' => [new Row(), 'row', Role::Group, ['gap' => 0.0, 'padding' => 0.0, 'grow' => 0.0]];
        yield 'label' => [new Label(), 'label', Role::Label, ['text' => '', 'grow' => 0.0]];
        yield 'button' => [new Button(), 'button', Role::Button, ['label' => '', 'enabled' => true, 'grow' => 0.0]];
        yield 'checkbox' => [new Checkbox(), 'checkbox', Role::CheckBox, ['label' => '', 'checked' => false, 'enabled' => true, 'grow' => 0.0]];
        yield 'text input' => [new TextInput(), 'text_input', Role::TextInput, ['text' => '', 'placeholder' => '', 'enabled' => true, 'grow' => 0.0]];
        yield 'progress bar' => [new ProgressBar(), 'progress_bar', Role::ProgressIndicator, ['value' => 0.0, 'indeterminate' => false, 'grow' => 0.0]];
        yield 'scroll view' => [new ScrollView(), 'scroll_view', Role::ScrollView, ['grow' => 0.0]];
        yield 'canvas' => [new Canvas(), 'canvas', Role::Canvas, ['width' => 200.0, 'height' => 150.0, 'ops' => [], 'grow' => 0.0]];
    }

    /**
     * @param array<string, mixed> $props
     */
    #[DataProvider('defaults')]
    public function testAWidgetMadeWithNoArgumentsDescribesTheShimsDefaults(Widget $widget, string $type, Role $role, array $props): void
    {
        self::assertSame($type, $widget->type());
        self::assertSame($role, $widget->role());
        self::assertSame($props, $widget->props(), 'every property, with its value, in the shim\'s names');
        self::assertNull($widget->key());
        self::assertNull($widget->accessibleLabel());
        self::assertSame([], $widget->children());
    }

    public function testThePropertiesCarryTheValuesGivenInTheShimsNames(): void
    {
        $ops = [['op' => 'circle', 'x' => 10, 'y' => 10, 'r' => 5, 'fill' => '#FF0000']];

        self::assertSame(['gap' => 8.0, 'padding' => 16.0, 'grow' => 1.0], new Column(gap: 8, padding: 16, grow: 1)->props());
        self::assertSame(['gap' => 4.5, 'padding' => 2.0, 'grow' => 0.0], new Row(gap: 4.5, padding: 2)->props());
        self::assertSame(['text' => 'Hello', 'grow' => 2.0], new Label(text: 'Hello', grow: 2)->props());
        self::assertSame(['label' => 'Scan', 'enabled' => false, 'grow' => 0.0], new Button(label: 'Scan', enabled: false)->props());
        self::assertSame(['label' => 'Ok', 'checked' => true, 'enabled' => false, 'grow' => 0.0], new Checkbox(label: 'Ok', checked: true, enabled: false)->props());
        self::assertSame(['text' => 'ada', 'placeholder' => 'Name', 'enabled' => true, 'grow' => 1.0], new TextInput(value: 'ada', placeholder: 'Name', grow: 1)->props(), '`value` is the shim\'s `text`');
        self::assertSame(['value' => 0.25, 'indeterminate' => true, 'grow' => 0.0], new ProgressBar(value: 0.25, indeterminate: true)->props());
        self::assertSame(['width' => 300.0, 'height' => 40.0, 'ops' => $ops, 'grow' => 0.0], new Canvas(ops: $ops, width: 300, height: 40)->props());
    }

    public function testKeyAndAccessibleLabelAreReported(): void
    {
        $button = new Button(label: '⟳', key: 'refresh', accessibleLabel: 'Refresh the list');

        self::assertSame('refresh', $button->key());
        self::assertSame('Refresh the list', $button->accessibleLabel());
        self::assertArrayNotHasKey('key', $button->props(), 'the key is the tree\'s, not a shim property');
    }

    public function testHandlersAreKeptAsGivenAndAreNullWhenNotSet(): void
    {
        $click = static fn(): null => null;
        $toggle = static fn(bool $checked): bool => $checked;
        $change = static fn(string $text): string => $text;
        $submit = static fn(): null => null;

        self::assertSame($click, new Button(onClick: $click)->onClick);
        self::assertSame($toggle, new Checkbox(onToggle: $toggle)->onToggle);
        $input = new TextInput(onChange: $change, onSubmit: $submit);
        self::assertSame($change, $input->onChange);
        self::assertSame($submit, $input->onSubmit);
        self::assertNull(new Button()->onClick);
        self::assertNull(new TextInput(onChange: $change)->onSubmit);
    }

    public function testAHandlerIsNotAProperty(): void
    {
        $first = new Button(label: 'Go', onClick: static fn(): int => 1);
        $second = new Button(label: 'Go', onClick: static fn(): int => 2);

        self::assertSame($first->props(), $second->props(), 'a new closure for the same event changes nothing the shim sees');
    }

    public function testContainersKeepTheirChildrenInOrderAndLeaveOutNulls(): void
    {
        $a = new Label(text: 'a');
        $b = new Label(text: 'b');
        $bar = new ProgressBar();

        foreach ([false, true] as $busy) {
            $column = new Column(children: [$a, $busy ? $bar : null, $b, null]);
            self::assertSame($busy ? [$a, $bar, $b] : [$a, $b], $column->children());
            self::assertSame($column->children(), $column->children, 'the public property is the same list');
        }
        self::assertSame([$b, $a], new Row(children: [null, $b, $a])->children());
    }

    public function testAScrollViewHasItsOneChildOrNone(): void
    {
        $child = new Column();

        self::assertSame([$child], new ScrollView(child: $child)->children());
        self::assertSame([], new ScrollView()->children());
    }

    public function testKeysMayMixWithUnkeyedSiblingsAndRepeatInOtherParents(): void
    {
        $tree = new Column(children: [
            new Row(key: 'top', children: [new Label(key: 'x'), new Label(), new Label()]),
            new Label(),
            new Row(key: 'bottom', children: [new Label(key: 'x')]),
        ]);

        self::assertCount(3, $tree->children());
    }

    public function testTwoSiblingsWithTheSameKeyAreRefused(): void
    {
        $this->assertRefused(
            static fn(): Row => new Row(children: [new Label(key: 'a'), new Button(key: 'b'), new Label(key: 'a')]),
            'Row: two children have the key "a"',
        );
    }

    public function testARefusedKeyIsQuotedSafely(): void
    {
        $this->assertRefused(
            static fn(): Column => new Column(children: [new Label(key: "x\n\"y"), new Label(key: "x\n\"y")]),
            'Column: two children have the key "x\\n\\"y"',
        );
        $this->assertRefused(
            static fn(): Column => new Column(children: [new Label(key: str_repeat('k', 200)), new Label(key: str_repeat('k', 200))]),
            'Column: two children have the key "' . str_repeat('k', 29) . '..."',
        );
    }

    public function testChildrenWithArrayKeysAreRefused(): void
    {
        $this->assertRefused(static fn(): Column => new Column(children: ['first' => new Label()]), 'Column: children must be a list');
        $this->assertRefused(static fn(): Row => new Row(children: [1 => new Label()]), 'Row: children must be a list');
    }

    /**
     * @return iterable<string, array{Closure(): Widget, non-empty-string}>
     */
    public static function refused(): iterable
    {
        $tooLong = str_repeat('a', 65_537);
        $badUtf8 = "caf\xC3";

        yield 'gap below 0' => [static fn(): Widget => new Column(gap: -1), 'Column: gap must be a number from 0 to 10000'];
        yield 'gap above 10,000' => [static fn(): Widget => new Row(gap: 10_000.5), 'Row: gap must be a number from 0 to 10000'];
        yield 'padding not a number' => [static fn(): Widget => new Column(padding: NAN), 'Column: padding must be a number from 0 to 10000'];
        yield 'padding infinite' => [static fn(): Widget => new Row(padding: INF), 'Row: padding must be a number from 0 to 10000'];
        yield 'grow below 0' => [static fn(): Widget => new Label(grow: -0.1), 'Label: grow must be a number from 0 to 1000'];
        yield 'grow above 1,000' => [static fn(): Widget => new Button(grow: 1001), 'Button: grow must be a number from 0 to 1000'];
        yield 'progress above 1' => [static fn(): Widget => new ProgressBar(value: 1.01), 'ProgressBar: value must be a number from 0 to 1'];
        yield 'progress below 0' => [static fn(): Widget => new ProgressBar(value: -0.5), 'ProgressBar: value must be a number from 0 to 1'];
        yield 'canvas too wide' => [static fn(): Widget => new Canvas(width: 10_001), 'Canvas: width must be a number from 0 to 10000'];
        yield 'canvas negative height' => [static fn(): Widget => new Canvas(height: -1), 'Canvas: height must be a number from 0 to 10000'];
        yield 'canvas ops with keys' => [static fn(): Widget => new Canvas(ops: ['a' => ['op' => 'rect']]), 'Canvas: ops must be a list'];
        yield 'canvas ops too many' => [static fn(): Widget => new Canvas(ops: array_fill(0, 4_097, ['op' => 'rect'])), 'Canvas: ops has more than 4096 operations'];
        yield 'label text too long' => [static fn(): Widget => new Label(text: $tooLong), 'Label: text is longer than 65536 bytes'];
        yield 'button label too long' => [static fn(): Widget => new Button(label: $tooLong), 'Button: label is longer than 65536 bytes'];
        yield 'checkbox label too long' => [static fn(): Widget => new Checkbox(label: $tooLong), 'Checkbox: label is longer than 65536 bytes'];
        yield 'text value too long' => [static fn(): Widget => new TextInput(value: $tooLong), 'TextInput: value is longer than 65536 bytes'];
        yield 'placeholder too long' => [static fn(): Widget => new TextInput(placeholder: $tooLong), 'TextInput: placeholder is longer than 65536 bytes'];
        yield 'label text not UTF-8' => [static fn(): Widget => new Label(text: $badUtf8), 'Label: text is not valid UTF-8'];
        yield 'button label not UTF-8' => [static fn(): Widget => new Button(label: $badUtf8), 'Button: label is not valid UTF-8'];
        yield 'checkbox label not UTF-8' => [static fn(): Widget => new Checkbox(label: $badUtf8), 'Checkbox: label is not valid UTF-8'];
        yield 'text value not UTF-8' => [static fn(): Widget => new TextInput(value: $badUtf8), 'TextInput: value is not valid UTF-8'];
        yield 'placeholder not UTF-8' => [static fn(): Widget => new TextInput(placeholder: $badUtf8), 'TextInput: placeholder is not valid UTF-8'];
        yield 'empty key' => [static fn(): Widget => new Label(key: ''), 'Label: key must not be empty'];
        yield 'key too long' => [static fn(): Widget => new ScrollView(key: str_repeat('k', 257)), 'ScrollView: key is longer than 256 bytes'];
        yield 'key not UTF-8' => [static fn(): Widget => new Canvas(key: $badUtf8), 'Canvas: key is not valid UTF-8'];
        yield 'accessible label too long' => [static fn(): Widget => new ProgressBar(accessibleLabel: str_repeat('l', 1_025)), 'ProgressBar: accessibleLabel is longer than 1024 bytes'];
        yield 'accessible label not UTF-8' => [static fn(): Widget => new Checkbox(accessibleLabel: $badUtf8), 'Checkbox: accessibleLabel is not valid UTF-8'];
        yield 'text input grow' => [static fn(): Widget => new TextInput(grow: -1), 'TextInput: grow must be a number from 0 to 1000'];
        yield 'checkbox grow' => [static fn(): Widget => new Checkbox(grow: 2000), 'Checkbox: grow must be a number from 0 to 1000'];
        yield 'progress grow' => [static fn(): Widget => new ProgressBar(grow: -1), 'ProgressBar: grow must be a number from 0 to 1000'];
        yield 'scroll view grow' => [static fn(): Widget => new ScrollView(grow: NAN), 'ScrollView: grow must be a number from 0 to 1000'];
        yield 'canvas grow' => [static fn(): Widget => new Canvas(grow: INF), 'Canvas: grow must be a number from 0 to 1000'];
        yield 'column grow' => [static fn(): Widget => new Column(grow: -1), 'Column: grow must be a number from 0 to 1000'];
        yield 'row grow' => [static fn(): Widget => new Row(grow: 1000.1), 'Row: grow must be a number from 0 to 1000'];
        yield 'column key' => [static fn(): Widget => new Column(key: ''), 'Column: key must not be empty'];
        yield 'row label' => [static fn(): Widget => new Row(accessibleLabel: $badUtf8), 'Row: accessibleLabel is not valid UTF-8'];
        yield 'button key' => [static fn(): Widget => new Button(key: ''), 'Button: key must not be empty'];
        yield 'text input key' => [static fn(): Widget => new TextInput(key: ''), 'TextInput: key must not be empty'];
    }

    /**
     * @param Closure(): Widget $make
     * @param non-empty-string $message
     */
    #[DataProvider('refused')]
    public function testAValueTheShimWouldRefuseIsRefusedWhenTheWidgetIsMade(Closure $make, string $message): void
    {
        $this->assertRefused($make, $message);
    }

    public function testTheLimitsThemselvesAreAccepted(): void
    {
        $atLimit = [
            new Column(gap: 10_000, padding: 10_000, grow: 1000),
            new Row(gap: 0, padding: 0, grow: 0),
            new Label(text: str_repeat('a', 65_536), key: str_repeat('k', 256), accessibleLabel: str_repeat('l', 1_024)),
            new ProgressBar(value: 0),
            new ProgressBar(value: 1),
            new Canvas(ops: array_fill(0, 4_096, ['op' => 'rect']), width: 10_000, height: 0),
            new TextInput(value: 'naïve – 日本語 🙂', placeholder: str_repeat('p', 65_536)),
        ];

        self::assertCount(7, $atLimit);
    }

    /**
     * @param Closure(): mixed $make
     * @param non-empty-string $message
     */
    private function assertRefused(Closure $make, string $message): void
    {
        try {
            $make();
            self::fail("expected a refusal: {$message}");
        } catch (InvalidWidgetException $refusal) {
            self::assertStringStartsWith($message, $refusal->getMessage());
        }
    }
}
