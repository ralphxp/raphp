<?php

declare(strict_types=1);

namespace Raphp\Ui\Event;

/**
 * The rest of the pipeline, as a middleware sees it: the next middleware, and at the end the widget's handler.
 */
interface UiHandler
{
    public function handle(UiEvent $event): void;
}
