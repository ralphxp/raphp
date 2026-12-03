<?php

declare(strict_types=1);

namespace Raphp\Ui\Event;

use Raphp\Ui\Widget\Widget;

/**
 * One event from the shim, as the UI framework hands it to handlers, middleware and PSR-14 listeners.
 *
 * `widgetId` is the widget the event is about (`widget`, or `target` for pointer and key events); `widget` is that
 * widget **as the render current when the event was dispatched** described it, or null when the event is about no
 * widget or about one that render no longer has (R15).
 */
final readonly class UiEvent
{
    /**
     * @param array<string, mixed> $fields every field of the shim's event, `type` included
     */
    public function __construct(
        public string $type,
        public array $fields,
        public ?int $window = null,
        public ?int $widgetId = null,
        public ?Widget $widget = null,
    ) {}
}
