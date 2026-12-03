<?php

declare(strict_types=1);

namespace Raphp\Ui\Tree;

/**
 * Hands out the shim's widget ids: 1, 2, 3, ... and never one twice (`docs/protocol/shim-commands.md`: ids only go
 * up and are never reused). One series per shim, shared by every window's tree, so two windows never use one id.
 *
 * Because an id is never reused, an event that names the id of a destroyed widget can never be mistaken for one
 * about a newer widget (R15, rule 4).
 */
final class WidgetIds
{
    /** @var int<0, max> */
    private int $last = 0;

    /** @return positive-int */
    public function next(): int
    {
        return ++$this->last;
    }

    /**
     * The last id handed out, 0 before the first.
     *
     * @return int<0, max>
     */
    public function last(): int
    {
        return $this->last;
    }
}
