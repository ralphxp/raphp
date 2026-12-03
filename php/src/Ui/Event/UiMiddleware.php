<?php

declare(strict_types=1);

namespace Raphp\Ui\Event;

/**
 * One layer around a widget's handler, shaped like PSR-15 and like the RPC middleware (FRAMEWORK 4.8): it may look
 * at the event, pass it on with `$next->handle()`, or stop it by not calling `$next`. Layers run in registration
 * order, the first outermost, inside the handler's own Fiber, so a layer may suspend (await) too.
 */
interface UiMiddleware
{
    public function process(UiEvent $event, UiHandler $next): void;
}
