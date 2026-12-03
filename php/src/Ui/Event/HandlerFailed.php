<?php

declare(strict_types=1);

namespace Raphp\Ui\Event;

use Throwable;

/**
 * Published to PSR-14 listeners when a widget's handler (or a middleware around it) threw. The failure has also
 * been logged, and the UI carries on.
 */
final readonly class HandlerFailed
{
    public function __construct(
        public UiEvent $event,
        public string $handler,
        public Throwable $error,
    ) {}
}
