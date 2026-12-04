<?php

declare(strict_types=1);

namespace Raphp\Core\Logging;

use DateTimeImmutable;

/** One log line before it is written: when, which channel, how severe, the message, its context. */
final readonly class LogRecord
{
    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $extra what processors add
     */
    public function __construct(
        public DateTimeImmutable $datetime,
        public string $channel,
        public LogLevel $level,
        public string $message,
        public array $context = [],
        public array $extra = [],
    ) {}

    /** @param ?array<string, mixed> $context */
    public function with(?array $context = null, ?string $message = null): self
    {
        return new self($this->datetime, $this->channel, $this->level, $message ?? $this->message, $context ?? $this->context, $this->extra);
    }
}
