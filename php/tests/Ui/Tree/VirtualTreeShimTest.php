<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Tree;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Raphp\Tests\Support\ShimFixture;
use Raphp\Ui\Ffi\Shim;
use Raphp\Ui\Ffi\ShimEvent;
use Raphp\Ui\Tree\VirtualTree;
use Raphp\Ui\Tree\WidgetIds;
use Raphp\Ui\Widget\Button;
use Raphp\Ui\Widget\Checkbox;
use Raphp\Ui\Widget\Column;
use Raphp\Ui\Widget\Label;
use Raphp\Ui\Widget\ProgressBar;
use Raphp\Ui\Widget\Row;
use Raphp\Ui\Widget\ScrollView;
use Raphp\Ui\Widget\Widget;

/**
 * The virtual tree against the real shim (plan P4.2): random screens, changed a little at a time, are patched into
 * one window by the tree's commands; after every render the shim reports no error, holds as many widgets as the
 * tree, and draws **exactly the same picture** as a second window built from scratch from the same widgets. So the
 * commands are not only accepted, they produce the right tree, in the right order, with the right properties.
 *
 * @phpstan-type Spec array{type: string, key: ?string, text: string, flag: bool, number: float, children: list<mixed>}
 */
final class VirtualTreeShimTest extends TestCase
{
    private const int PATCHED = 1;

    private const array CONTAINERS = ['column', 'row', 'scroll_view'];

    private const array LEAVES = ['label', 'button', 'checkbox', 'progress_bar'];

    private const array KEYS = ['a', 'b', 'c', 'd'];

    /** @var list<string> */
    private const array WORDS = ['alpha', 'beta', 'gamma', 'delta', 'omega', 'kappa', 'sigma', 'theta'];

    private int $serial = 0;

    /**
     * @return iterable<string, array{int}>
     */
    public static function seeds(): iterable
    {
        yield 'seed 1' => [1];
        yield 'seed 2' => [2];
        yield 'seed 3' => [3];
        yield 'seed 4' => [4];
    }

    #[DataProvider('seeds')]
    public function testEveryRenderPatchedIntoTheShimDrawsWhatAFreshBuildDraws(int $seed): void
    {
        mt_srand($seed);
        $library = ShimFixture::library();
        $patched = $library->start();
        $fresh = $library->start();
        try {
            $this->send($patched, [['op' => 'window.create', 'id' => self::PATCHED, 'width' => 360, 'height' => 480]]);
            $tree = new VirtualTree(self::PATCHED, new WidgetIds());
            $freshIds = new WidgetIds();
            $spec = $this->randomContainer(0);

            for ($step = 0; $step < 25; ++$step) {
                if ($step > 0) {
                    for ($edits = mt_rand(1, 3); $edits > 0; --$edits) {
                        $spec = $this->edit($spec, 0);
                    }
                }
                $widget = $this->widget($spec);
                $context = "seed {$seed}, step {$step}";

                $this->send($patched, $tree->render($widget), $context);
                $patched->advance(20);
                self::assertSame($tree->size(), $patched->diagnostics()['widgets'] ?? null, "{$context}: the shim holds the tree's widgets, no more");

                // A fresh window from scratch, with the same widgets (its own ids).
                $window = $step + 1;
                $this->send($fresh, [['op' => 'window.create', 'id' => $window, 'width' => 360, 'height' => 480]], $context);
                $this->send($fresh, new VirtualTree($window, $freshIds)->render($widget), $context);
                $fresh->advance(20);

                self::assertTrue(
                    $patched->frame(self::PATCHED)->pixels === $fresh->frame($window)->pixels,
                    "{$context}: the patched window and a fresh build draw different pictures",
                );
                $this->send($fresh, [['op' => 'window.destroy', 'id' => $window]], $context);
            }
        } finally {
            $patched->close();
            $fresh->close();
        }
    }

    /**
     * @param list<array<string, mixed>> $commands
     */
    private function send(Shim $shim, array $commands, string $context = 'setup'): void
    {
        if ($commands === []) {
            return;
        }
        $shim->send($commands);
        $shim->advance(0);
        $errors = array_values(array_filter($shim->drain(), static fn(ShimEvent $event): bool => $event->type === 'error'));
        self::assertSame([], array_map(static fn(ShimEvent $event): array => $event->fields, $errors), "{$context}: the shim refused a command");
    }

    /**
     * @return Spec
     */
    private function randomContainer(int $depth): array
    {
        $type = self::CONTAINERS[mt_rand(0, $depth === 0 ? 1 : 2)];
        $spec = $this->node($type, null);
        $count = $type === 'scroll_view' ? mt_rand(0, 1) : mt_rand(0, 4);
        $spec['children'] = $this->withKeys(array_map(fn(): array => $this->random($depth + 1), $count === 0 ? [] : range(1, $count)));

        return $spec;
    }

    /**
     * @return Spec
     */
    private function random(int $depth): array
    {
        return $depth < 3 && mt_rand(0, 3) === 0 ? $this->randomContainer($depth) : $this->node(self::LEAVES[mt_rand(0, 3)], null);
    }

    /**
     * @return Spec
     */
    private function node(string $type, ?string $key): array
    {
        return [
            'type' => $type,
            'key' => $key,
            'text' => self::WORDS[mt_rand(0, 7)] . ' ' . ++$this->serial,
            'flag' => mt_rand(0, 1) === 1,
            'number' => mt_rand(0, 4) / 4,
            'children' => [],
        ];
    }

    /**
     * Gives some children keys, never two the same.
     *
     * @param list<Spec> $children
     *
     * @return list<Spec>
     */
    private function withKeys(array $children): array
    {
        $free = self::KEYS;
        shuffle($free);
        foreach ($children as $index => $child) {
            $children[$index]['key'] = mt_rand(0, 1) === 1 ? array_pop($free) : null;
        }

        return $children;
    }

    /**
     * One random change somewhere in the tree: a property, a child added or removed, the children shuffled, a type
     * or a key changed.
     *
     * @param Spec $spec
     *
     * @return Spec
     */
    private function edit(array $spec, int $depth): array
    {
        /** @var list<Spec> $children */
        $children = $spec['children'];
        if ($children !== [] && mt_rand(0, 2) > 0) {
            $index = mt_rand(0, count($children) - 1);
            $children[$index] = $this->edit($children[$index], $depth + 1);
            $spec['children'] = $children;

            return $spec;
        }

        $isContainer = in_array($spec['type'], self::CONTAINERS, true);
        $limit = $spec['type'] === 'scroll_view' ? 1 : 5;
        switch (mt_rand(0, 6)) {
            case 0:
                $spec['text'] = self::WORDS[mt_rand(0, 7)] . ' ' . ++$this->serial;
                $spec['number'] = mt_rand(0, 4) / 4;

                break;

            case 1:
                $spec['flag'] = !$spec['flag'];

                break;

            case 2:
                if ($isContainer && count($children) < $limit) {
                    array_splice($children, mt_rand(0, count($children)), 0, [$this->random($depth + 1)]);
                    $spec['children'] = $this->rekeyNew($children);
                }

                break;

            case 3:
                if ($children !== []) {
                    array_splice($children, mt_rand(0, count($children) - 1), 1);
                    $spec['children'] = $children;
                }

                break;

            case 4:
                shuffle($children);
                $spec['children'] = $children;

                break;

            case 5:
                $types = $isContainer ? self::CONTAINERS : self::LEAVES;
                $spec['type'] = $types[mt_rand(0, count($types) - 1)];
                if ($spec['type'] === 'scroll_view') {
                    $spec['children'] = array_slice($children, 0, 1);
                }

                break;

            default:
                $spec['key'] = $spec['key'] === null ? 'k' . ++$this->serial : null;
        }

        return $spec;
    }

    /**
     * After an insert: the new child (the one without a serial key yet) may take a free key.
     *
     * @param list<Spec> $children
     *
     * @return list<Spec>
     */
    private function rekeyNew(array $children): array
    {
        $used = array_filter(array_column($children, 'key'), static fn(mixed $key): bool => $key !== null);
        $free = array_values(array_diff(self::KEYS, $used));
        foreach ($children as $index => $child) {
            if ($child['key'] === null && $free !== [] && mt_rand(0, 2) === 0) {
                $children[$index]['key'] = array_pop($free);

                break;
            }
        }

        return $children;
    }

    /**
     * @param Spec $spec
     */
    private function widget(array $spec): Widget
    {
        /** @var list<Spec> $childSpecs */
        $childSpecs = $spec['children'];
        $children = array_map($this->widget(...), $childSpecs);
        $key = $spec['key'];

        return match ($spec['type']) {
            'column' => new Column(children: $children, gap: $spec['number'] * 8, padding: 4, key: $key),
            'row' => new Row(children: $children, gap: $spec['flag'] ? 6 : 2, key: $key),
            'scroll_view' => new ScrollView(child: $children[0] ?? null, grow: $spec['flag'] ? 1 : 0, key: $key),
            'label' => new Label(text: $spec['text'], key: $key),
            'button' => new Button(label: $spec['text'], enabled: $spec['flag'], key: $key),
            'checkbox' => new Checkbox(label: $spec['text'], checked: $spec['flag'], key: $key),
            default => new ProgressBar(value: $spec['number'], key: $key),
        };
    }
}
