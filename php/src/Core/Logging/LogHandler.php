<?php

declare(strict_types=1);

namespace Raphp\Core\Logging;

/** Where log records go: a stream, memory, nowhere. */
interface LogHandler
{
    public function isHandling(LogLevel $level): bool;

    public function handle(LogRecord $record): void;
}
