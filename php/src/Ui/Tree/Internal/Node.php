<?php

declare(strict_types=1);

namespace Raphp\Ui\Tree\Internal;

use Raphp\Ui\Widget\Widget;

/**
 * A widget that exists in the shim: its id there, the description it was last given, and its children as the shim
 * has them.
 *
 * @internal
 */
final class Node
{
    /** @var list<Node> */
    public array $children = [];

    /** @param positive-int $id */
    public function __construct(
        public readonly int $id,
        public Widget $widget,
    ) {}
}
