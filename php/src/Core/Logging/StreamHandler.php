<?php

declare(strict_types=1);

namespace Raphp\Core\Logging;

/** Writes log lines to a stream (`php://stderr` by default), from a level up. */
final class StreamHandler implements LogHandler
{
    /** @var resource|null */
    private $stream = null;

    /** @param resource|string $target a stream resource, or a stream URL opened at the first line */
    public function __construct(private readonly mixed $target = 'php://stderr', private readonly LogLevel $level = LogLevel::Debug, private readonly LineLogFormatter $formatter = new LineLogFormatter()) {}

    public function getLevel(): LogLevel
    {
        return $this->level;
    }

    public function isHandling(LogLevel $level): bool
    {
        return $level->isAtLeast($this->level);
    }

    public function handle(LogRecord $record): void
    {
        if (!$this->isHandling($record->level)) {
            return;
        }
        if ($this->stream === null) {
            if (is_resource($this->target)) {
                $this->stream = $this->target;
            } else {
                $opened = @fopen((string) $this->target, 'a');
                if ($opened === false) {
                    throw new \UnexpectedValueException('the log stream ' . (string) $this->target . ' cannot be opened');
                }
                $this->stream = $opened;
            }
        }
        fwrite($this->stream, $this->formatter->format($record));
    }
}
