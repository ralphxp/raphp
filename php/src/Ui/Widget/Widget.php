<?php

declare(strict_types=1);

namespace Raphp\Ui\Widget;

/**
 * One node of what a screen's `build()` returns: an immutable value object, made with a constructor and named
 * arguments, checked when it is made.
 *
 * A widget describes; it does not live in the shim. The virtual tree (P4.2) compares two descriptions and sends the
 * shim only the difference, so a widget has no shim id of its own. Its identity across renders is its place: its
 * parent, then its `key` among its siblings if it has one, otherwise its position, and its type.
 *
 * Handlers are typed properties of the widgets that have them (`Button::$onClick`, `Checkbox::$onToggle`,
 * `TextInput::$onChange` and `$onSubmit`), each with the exact arguments event dispatch passes (P4.4). They are not
 * part of the comparison between renders: a new closure for the same event changes nothing in the shim.
 */
interface Widget
{
    /** The shim's widget type (`docs/protocol/shim-commands.md`), such as `button`. */
    public function type(): string;

    /** What the widget is for (accessibility). */
    public function role(): Role;

    /**
     * Its identity among its siblings, kept across renders even when siblings are added, removed or moved. Unique
     * among the children of one parent; null means "my position is my identity".
     */
    public function key(): ?string;

    /** The name assistive technology reads when the visible text is not enough (an icon button). */
    public function accessibleLabel(): ?string;

    /**
     * The shim properties of this widget, every one with its value (defaults included), in the shim's names.
     *
     * @return array<string, bool|float|string|list<array<string, mixed>>>
     */
    public function props(): array;

    /** @return list<Widget> */
    public function children(): array;
}
