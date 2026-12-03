<?php

declare(strict_types=1);

namespace Raphp\Tracing;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Adds the current `trace` and `span` ids to every log record written inside a trace (plan P9.7), unless the record
 * names them itself. {@see \Raphp\Core\Logging\LoggerFactory} adds it to the loggers it makes.
 */
final readonly class TraceProcessor implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $context = Trace::current();
        if ($context === null || array_key_exists('trace', $record->context)) {
            return $record;
        }

        return $record->with(context: ['trace' => $context->traceId, 'span' => $context->spanId, ...$record->context]);
    }
}
