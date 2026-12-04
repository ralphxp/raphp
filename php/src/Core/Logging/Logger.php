<?php

declare(strict_types=1);

namespace Raphp\Core\Logging;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\InvalidArgumentException;
use Stringable;

/**
 * Raphp's PSR-3 logger (plan P10.8, in place of Monolog): a channel, handlers, and processors that may add to each
 * record (the trace ids: {@see \Raphp\Tracing\TraceProcessor}). Times are in UTC, from the clock given.
 */
final class Logger extends AbstractLogger
{
    private readonly DateTimeZone $utc;

    /**
     * @param list<LogHandler> $handlers
     * @param list<Closure(LogRecord): LogRecord|callable(LogRecord): LogRecord> $processors
     */
    public function __construct(
        private readonly string $channel,
        private readonly array $handlers = [],
        private readonly array $processors = [],
        private readonly ?ClockInterface $clock = null,
    ) {
        $this->utc = new DateTimeZone('UTC');
    }

    public function getName(): string
    {
        return $this->channel;
    }

    /** @return list<LogHandler> */
    public function getHandlers(): array
    {
        return $this->handlers;
    }

    /**
     * The same channel, processors and clock with other handlers.
     *
     * @param list<LogHandler> $handlers
     */
    public function withHandlers(array $handlers): self
    {
        return new self($this->channel, $handlers, $this->processors, $this->clock);
    }

    /** The same handlers and processors under another channel name. */
    public function withName(string $channel): self
    {
        return new self($channel, $this->handlers, $this->processors, $this->clock);
    }

    /**
     * @param mixed $level a PSR-3 level ('error', `Psr\Log\LogLevel::ERROR`) or a {@see LogLevel}
     * @param array<array-key, mixed> $context
     *
     * @throws InvalidArgumentException when the level is not one of the eight
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $level = $level instanceof LogLevel ? $level : (is_string($level) ? LogLevel::tryFrom(strtolower($level)) : null);
        if ($level === null) {
            throw new InvalidArgumentException('not a log level');
        }
        $handling = array_filter($this->handlers, static fn(LogHandler $handler): bool => $handler->isHandling($level));
        if ($handling === []) {
            return;
        }
        $now = $this->clock?->now() ?? new DateTimeImmutable();
        /** @var array<string, mixed> $context */
        $record = new LogRecord($now->setTimezone($this->utc), $this->channel, $level, (string) $message, $context);
        foreach ($this->processors as $processor) {
            $record = $processor($record);
        }
        foreach ($handling as $handler) {
            $handler->handle($record);
        }
    }
}
