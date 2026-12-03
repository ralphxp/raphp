<?php

declare(strict_types=1);

namespace Raphp\Ui\Tree;

use Raphp\Ui\Widget\Widget;

/**
 * Finds the widget the last render gave a shim id, for an event that names it.
 */
interface WidgetLookup
{
    /** The widget, or null when no current render has it (never made, or removed since: R15). */
    public function widget(int $id): ?Widget;
}
