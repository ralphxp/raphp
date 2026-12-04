<?php

declare(strict_types=1);

namespace Raphp\Core\Logging;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Raphp\Tracing\TraceProcessor;

/**
 * Builds the PSR-3 logger (Raphp's own {@see Logger} since P10.8; FRAMEWORK 4.9).
 *
 * It writes one line per record to stderr by default. A worker's stderr is captured by
 * the master, which aggregates it with the worker's name (FRAMEWORK 14). Timestamps are in
 * UTC, and when a PSR-20 clock is given it supplies the time, so a test that controls the
 * clock also controls the log. Inside a trace, each record carries the `trace` and `span` ids
 * ({@see TraceProcessor}).
 */
final class LoggerFactory
{
    /**
     * @param resource|string $stream a stream resource or a stream URL such as "php://stderr"
     */
    public function create(
        LogLevel $level,
        mixed $stream = 'php://stderr',
        string $channel = 'raphp',
        ?ClockInterface $clock = null,
    ): LoggerInterface {
        return new Logger($channel, [new StreamHandler($stream, $level)], [new TraceProcessor()], $clock);
    }
}
