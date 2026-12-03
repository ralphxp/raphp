<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Widget;

use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\ShimEventRecorder;
use Raphp\Tests\Support\ShimFixture;
use Raphp\Ui\Ffi\ShimEvent;
use Raphp\Ui\Widget\Button;
use Raphp\Ui\Widget\Canvas;
use Raphp\Ui\Widget\Checkbox;
use Raphp\Ui\Widget\Column;
use Raphp\Ui\Widget\Label;
use Raphp\Ui\Widget\ProgressBar;
use Raphp\Ui\Widget\Row;
use Raphp\Ui\Widget\ScrollView;
use Raphp\Ui\Widget\TextInput;
use Raphp\Ui\Widget\Widget;

/**
 * The PHP widgets and the real shim agree (plan P4.1): every type name and every property a widget reports, at its
 * defaults and at the edges of its ranges, is accepted by the headless shim without a single `error` event. If the
 * shim's registry changes and the widgets do not, this test is the one that fails.
 */
final class WidgetShimAgreementTest extends AsyncTestCase
{
    public function testTheShimAcceptsEveryWidgetsTypeAndPropertiesAtTheDefaultsAndAtTheEdges(): void
    {
        $widgets = [
            new Column(), new Row(), new Label(), new Button(), new Checkbox(), new TextInput(), new ProgressBar(),
            new ScrollView(), new Canvas(),
            new Column(gap: 10_000, padding: 10_000, grow: 1000),
            new Row(gap: 0.5, padding: 0.25, grow: 0.125),
            new Label(text: str_repeat('a', 65_536), grow: 1),
            new Button(label: 'Scan', enabled: false),
            new Checkbox(label: 'Subscribe', checked: true, enabled: false),
            new TextInput(value: 'naïve – 日本語 🙂', placeholder: str_repeat('p', 65_536), enabled: false),
            new ProgressBar(value: 1, indeterminate: true),
            new ProgressBar(value: 0),
            new Canvas(ops: [['op' => 'rect', 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 10, 'fill' => '#FF0000']], width: 10_000, height: 0),
        ];

        $shim = ShimFixture::library()->start();
        try {
            $recorder = new ShimEventRecorder($shim);
            $commands = [];
            foreach ($widgets as $index => $widget) {
                $commands[] = ['op' => 'widget.create', 'id' => $index + 1, 'type' => $widget->type(), 'props' => $widget->props()];
            }
            $batch = $shim->send($commands);
            $events = $recorder->until(ShimEventRecorder::batchDone($batch));
        } finally {
            $shim->close();
        }

        $errors = array_values(array_filter($events, static fn(ShimEvent $event): bool => $event->type === 'error'));
        self::assertSame([], array_map(static fn(ShimEvent $event): array => $event->fields, $errors));
        $done = end($events);
        self::assertNotFalse($done);
        self::assertSame(count($widgets), $done->fields['applied']);
    }

    public function testTheShimAcceptsAContainerWithItsChildrenAsTheWidgetsDescribeThem(): void
    {
        $tree = new Column(children: [new Label(text: 'a'), new ScrollView(child: new Row(children: [new Button(label: 'b')]))]);

        $commands = [];
        $next = 1;
        $add = static function (Widget $widget, ?int $parent) use (&$add, &$commands, &$next): void {
            $id = $next++;
            $commands[] = ['op' => 'widget.create', 'id' => $id, 'type' => $widget->type(), 'props' => $widget->props()];
            if ($parent !== null) {
                $commands[] = ['op' => 'widget.append', 'parent' => $parent, 'child' => $id];
            }
            foreach ($widget->children() as $child) {
                $add($child, $id);
            }
        };
        $add($tree, null);
        $commands[] = ['op' => 'window.create', 'id' => 1];
        $commands[] = ['op' => 'window.set_root', 'id' => 1, 'widget' => 1];

        $shim = ShimFixture::library()->start();
        try {
            $recorder = new ShimEventRecorder($shim);
            $events = $recorder->until(ShimEventRecorder::batchDone($shim->send($commands)));
            $widgetCount = $shim->diagnostics()['widgets'] ?? null;
        } finally {
            $shim->close();
        }

        self::assertSame([], array_values(array_filter(array_map(static fn(ShimEvent $event): string => $event->type, $events), static fn(string $type): bool => $type === 'error')));
        self::assertSame(5, $widgetCount);
    }
}
