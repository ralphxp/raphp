<?php

declare(strict_types=1);

namespace Raphp\Tracing;

use Closure;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Throwable;

/**
 * Records spans (plan P9.7): a named, timed part of the work, written to the log as one line when it ends.
 *
 * ```php
 * $rows = $tracer->span('db.query', function (Span $span) use ($db) {
 *     $rows = $db->query('...');
 *     $span->set('rows', count($rows));
 *     return $rows;
 * });
 * // [..] raphp.INFO: span db.query {"trace":"4bf9...","span":"00f0...","parent":"a3ce...","ms":3.214,"status":"ok","rows":12}
 * ```
 *
 * A span inside a trace is a child of the current span; outside any trace it starts a new trace.
 */
final readonly class Tracer
{
    public function __construct(private LoggerInterface $logger, private string $level = LogLevel::INFO) {}

    /**
     * Runs `$work` as a span and logs the span when it ends: its time, and `ok` or `error` (the exception is thrown on).
     *
     * @template T
     *
     * @param Closure(Span): T $work
     * @param TraceContext|null $context the span's own context, for a span that continues a trace from elsewhere (as
     *                                  a request with a trusted header); by default a child of the current one
     *
     * @return T
     */
    public function span(string $name, Closure $work, ?TraceContext $context = null): mixed
    {
        $context ??= Trace::current()?->child() ?? TraceContext::start();
        $span = new Span($name, $context);
        $start = hrtime(true);
        $status = 'error';
        try {
            $result = Trace::run($context, static fn(): mixed => $work($span));
            $status = 'ok';

            return $result;
        } catch (Throwable $exception) {
            $span->set('error', $exception::class);

            throw $exception;
        } finally {
            $this->logger->log($this->level, "span {$name}", [
                'trace' => $context->traceId,
                'span' => $context->spanId,
                'parent' => $context->parentSpanId,
                'ms' => round((hrtime(true) - $start) / 1e6, 3),
                'status' => $status,
                ...$span->attributes(),
            ]);
        }
    }
}
