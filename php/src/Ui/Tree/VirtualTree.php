<?php

declare(strict_types=1);

namespace Raphp\Ui\Tree;

use Raphp\Ui\Tree\Internal\Node;
use Raphp\Ui\Tree\Internal\Sequence;
use Raphp\Ui\Widget\Widget;

/**
 * What one window shows, as the shim has it, and the commands that turn it into the next render
 * (`docs/protocol/virtual-tree.md`).
 *
 * `render()` compares the new widgets with the last ones and returns the shim commands for the difference, in the
 * order they must be applied. They belong in **one** batch: the shim tidies up focus and hover only after a batch,
 * so a focused widget that is moved (detached, then inserted again) keeps its focus only if both happen in one.
 *
 * **Identity.** A widget keeps its shim id from one render to the next while it is "the same": the same parent, the
 * same key among its siblings (or, for a widget with no key, the same position among the siblings with no key),
 * and the same type. Otherwise it is destroyed and a new one is made, with a new id.
 *
 * **Minimal.** A widget whose properties did not change gets no command; one that changed gets one `widget.set`
 * with only the changed properties; a whole subtree that goes is one `widget.destroy`; of the children that stay
 * under one parent, those in the longest run already in the right order stay put and only the others move
 * (`widget.remove`, then `widget.insert`).
 *
 * **Typed text (R15, rule 6).** With `TextRevisions`, a changed `text` of a text input goes in a `widget.set` of its
 * own, with `base_rev`: the revision the application's value is based on. The shim refuses it (`stale_text`) if the
 * user has typed since, and keeps the user's text.
 *
 * **Late events (R15).** `widget()` answers for the widgets of the last render only. An event about a widget the
 * last render removed (a click the user made before the destroy took effect) finds nothing and is ignored, and,
 * since ids are never reused, it can never be taken for an event about a newer widget.
 */
final class VirtualTree implements WidgetLookup
{
    private ?Node $root = null;

    /** @var array<int, Node> every widget of the last render, by shim id */
    private array $nodes = [];

    /** @var list<array<string, mixed>> the commands of the render in progress */
    private array $commands = [];

    /**
     * @param positive-int $window the shim's id of the window this tree fills; the window itself is made elsewhere
     * @param ?TextRevisions $revisions when given, a new `text` of a text input carries `base_rev` (R15 rule 6)
     */
    public function __construct(
        private readonly int $window,
        private readonly WidgetIds $ids,
        private readonly ?TextRevisions $revisions = null,
    ) {}

    /**
     * Makes the shim show `$root`: the commands for the difference from the last render, possibly none.
     *
     * @return list<array<string, mixed>>
     */
    public function render(Widget $root): array
    {
        $this->commands = [];

        if ($this->root === null) {
            $this->root = $this->mount($root);
            $this->commands[] = ['op' => 'window.set_root', 'id' => $this->window, 'widget' => $this->root->id];
        } elseif (!self::same($this->root, $root)) {
            $this->unmount($this->root);
            $this->root = $this->mount($root);
            $this->commands[] = ['op' => 'window.set_root', 'id' => $this->window, 'widget' => $this->root->id];
        } else {
            $this->patch($this->root, $root);
        }

        return $this->take();
    }

    /**
     * Takes everything away: the commands that destroy the whole tree (the window stays, with no root).
     *
     * @return list<array<string, mixed>>
     */
    public function clear(): array
    {
        $this->commands = [];
        if ($this->root !== null) {
            $this->unmount($this->root);
            $this->root = null;
        }

        return $this->take();
    }

    /**
     * The widget the last render gave this shim id, or null when there is none (never made here, or removed since).
     * Its handlers are the ones to run for an event about it.
     */
    public function widget(int $id): ?Widget
    {
        return ($this->nodes[$id] ?? null)?->widget;
    }

    /** The shim id of the root widget, or null before the first render and after `clear()`. */
    public function rootId(): ?int
    {
        return $this->root?->id;
    }

    /** How many widgets the last render left in the shim. */
    public function size(): int
    {
        return count($this->nodes);
    }

    /**
     * The shim ids of a widget's children, in order (empty for an unknown id): how the tree believes the shim has
     * them, for tests and diagnostics.
     *
     * @return list<int>
     */
    public function childIds(int $id): array
    {
        return array_map(static fn(Node $child): int => $child->id, ($this->nodes[$id] ?? null)->children ?? []);
    }

    /** @return list<array<string, mixed>> */
    private function take(): array
    {
        $commands = $this->commands;
        $this->commands = [];

        return $commands;
    }

    private static function same(Node $node, Widget $widget): bool
    {
        return $node->widget->type() === $widget->type() && $node->widget->key() === $widget->key();
    }

    /** Makes a widget and everything below it, not attached to anything yet. */
    private function mount(Widget $widget): Node
    {
        $node = new Node($this->ids->next(), $widget);
        $this->nodes[$node->id] = $node;
        $this->commands[] = ['op' => 'widget.create', 'id' => $node->id, 'type' => $widget->type(), 'props' => $widget->props()];

        foreach ($widget->children() as $childWidget) {
            $child = $this->mount($childWidget);
            $node->children[] = $child;
            $this->commands[] = ['op' => 'widget.append', 'parent' => $node->id, 'child' => $child->id];
        }

        return $node;
    }

    /** Destroys a widget and everything below it: one command for the shim, which destroys the subtree itself. */
    private function unmount(Node $node): void
    {
        $this->commands[] = ['op' => 'widget.destroy', 'id' => $node->id];
        $this->forget($node);
    }

    private function forget(Node $node): void
    {
        unset($this->nodes[$node->id]);
        $this->revisions?->forget($node->id);
        foreach ($node->children as $child) {
            $this->forget($child);
        }
    }

    /** Brings a widget that stays up to date: its changed properties, then its children. */
    private function patch(Node $node, Widget $widget): void
    {
        $old = $node->widget->props();
        $changed = [];
        foreach ($widget->props() as $name => $value) {
            if (!array_key_exists($name, $old) || $old[$name] !== $value) {
                $changed[$name] = $value;
            }
        }
        if ($this->revisions !== null && $widget->type() === 'text_input' && array_key_exists('text', $changed)) {
            // A text the user may have typed over goes alone: a stale_text refusal refuses the whole command, and
            // must not take the other properties with it.
            $text = ['text' => $changed['text']];
            unset($changed['text']);
            if ($changed !== []) {
                $this->commands[] = ['op' => 'widget.set', 'id' => $node->id, 'props' => $changed];
            }
            $this->commands[] = ['op' => 'widget.set', 'id' => $node->id, 'props' => $text, 'base_rev' => $this->revisions->baseOf($node->id)];
        } elseif ($changed !== []) {
            $this->commands[] = ['op' => 'widget.set', 'id' => $node->id, 'props' => $changed];
        }

        $node->widget = $widget;
        $this->patchChildren($node, $widget->children());
    }

    /**
     * @param list<Widget> $wanted
     */
    private function patchChildren(Node $parent, array $wanted): void
    {
        $old = $parent->children;

        // Match each wanted child with the old child that is the same widget: by key, or by position among the
        // children with no key; and only if the type is the same.
        $byKey = [];
        $unkeyed = [];
        foreach ($old as $index => $child) {
            $key = $child->widget->key();
            if ($key === null) {
                $unkeyed[] = $index;
            } else {
                $byKey[$key] = $index;
            }
        }
        /** @var array<int, int> $match wanted position => old position */
        $match = [];
        $nextUnkeyed = 0;
        foreach ($wanted as $position => $widget) {
            $key = $widget->key();
            $index = $key === null ? ($unkeyed[$nextUnkeyed++] ?? null) : ($byKey[$key] ?? null);
            if ($index !== null && self::same($old[$index], $widget)) {
                $match[$position] = $index;
            }
        }

        // The old children nobody wants any more go first.
        $kept = array_flip($match);
        foreach ($old as $index => $child) {
            if (!isset($kept[$index])) {
                $this->unmount($child);
            }
        }

        // Of the children that stay, the longest run already in order stays put; the others are detached ...
        $order = array_values($match);
        $stays = [];
        foreach (array_keys(Sequence::longestIncreasing($order)) as $at) {
            $stays[$order[$at]] = true;
        }
        foreach ($match as $index) {
            if (!isset($stays[$index])) {
                $this->commands[] = ['op' => 'widget.remove', 'id' => $old[$index]->id];
            }
        }

        // ... and every child that is not in place is inserted at its position, in order. Before position `p` is
        // handled the shim's list is the wanted children before `p`, then the children that stay, so the index is
        // always `p`.
        $children = [];
        foreach ($wanted as $position => $widget) {
            if (isset($match[$position])) {
                $child = $old[$match[$position]];
                $this->patch($child, $widget);
                if (!isset($stays[$match[$position]])) {
                    $this->commands[] = ['op' => 'widget.insert', 'parent' => $parent->id, 'child' => $child->id, 'index' => $position];
                }
            } else {
                $child = $this->mount($widget);
                $this->commands[] = ['op' => 'widget.insert', 'parent' => $parent->id, 'child' => $child->id, 'index' => $position];
            }
            $children[] = $child;
        }
        $parent->children = $children;
    }
}
