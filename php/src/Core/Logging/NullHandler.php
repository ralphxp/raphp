<?php

declare(strict_types=1);

namespace Raphp\Core\Logging;

/** Takes every record and keeps none. */
final class NullHandler implements LogHandler
{
    public function isHandling(LogLevel $level): bool
    {
        return true;
    }

    public function handle(LogRecord $record): void {}
}
