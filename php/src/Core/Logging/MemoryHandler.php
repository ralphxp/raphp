<?php

declare(strict_types=1);

namespace Raphp\Core\Logging;

/**
 * Keeps log records in memory, for tests: `getRecords()`, and the questions Monolog's TestHandler answered
 * (`hasErrorRecords()`, `hasErrorThatContains('...')`, and so for each level).
 */
final class MemoryHandler implements LogHandler
{
    /** @var list<LogRecord> */
    private array $records = [];

    public function __construct(private readonly LogLevel $level = LogLevel::Debug) {}

    public function isHandling(LogLevel $level): bool
    {
        return $level->isAtLeast($this->level);
    }

    public function handle(LogRecord $record): void
    {
        if ($this->isHandling($record->level)) {
            $this->records[] = $record;
        }
    }

    /** @return list<LogRecord> */
    public function getRecords(): array
    {
        return $this->records;
    }

    public function clear(): void
    {
        $this->records = [];
    }

    public function hasRecords(LogLevel $level): bool
    {
        return array_filter($this->records, static fn(LogRecord $record): bool => $record->level === $level) !== [];
    }

    public function hasRecordThatContains(string $text, LogLevel $level): bool
    {
        return array_filter($this->records, static fn(LogRecord $record): bool => $record->level === $level && str_contains($record->message, $text)) !== [];
    }

    /** @param callable(LogRecord): bool $test */
    public function hasRecordThatPasses(callable $test, LogLevel $level): bool
    {
        return array_filter($this->records, static fn(LogRecord $record): bool => $record->level === $level && $test($record)) !== [];
    }

    /** @param callable(LogRecord): bool $test */
    public function hasErrorThatPasses(callable $test): bool
    {
        return $this->hasRecordThatPasses($test, LogLevel::Error);
    }

    /** @param callable(LogRecord): bool $test */
    public function hasWarningThatPasses(callable $test): bool
    {
        return $this->hasRecordThatPasses($test, LogLevel::Warning);
    }

    public function hasErrorRecords(): bool
    {
        return $this->hasRecords(LogLevel::Error);
    }

    public function hasWarningRecords(): bool
    {
        return $this->hasRecords(LogLevel::Warning);
    }

    public function hasInfoRecords(): bool
    {
        return $this->hasRecords(LogLevel::Info);
    }

    public function hasDebugRecords(): bool
    {
        return $this->hasRecords(LogLevel::Debug);
    }

    public function hasErrorThatContains(string $text): bool
    {
        return $this->hasRecordThatContains($text, LogLevel::Error);
    }

    public function hasWarningThatContains(string $text): bool
    {
        return $this->hasRecordThatContains($text, LogLevel::Warning);
    }

    public function hasInfoThatContains(string $text): bool
    {
        return $this->hasRecordThatContains($text, LogLevel::Info);
    }

    public function hasDebugThatContains(string $text): bool
    {
        return $this->hasRecordThatContains($text, LogLevel::Debug);
    }

    public function hasCriticalThatContains(string $text): bool
    {
        return $this->hasRecordThatContains($text, LogLevel::Critical);
    }

    public function hasNoticeThatContains(string $text): bool
    {
        return $this->hasRecordThatContains($text, LogLevel::Notice);
    }
}
