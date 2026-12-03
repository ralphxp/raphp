<?php

declare(strict_types=1);

namespace Raphp\Async;

use Error;
use Throwable;

/**
 * A future failed and nothing ever looked at it: thrown into the event loop (its error handler sees it) when the
 * future is destroyed. Await the future, subscribe to it (map, catch, finally), or call {@see Future::ignore()}.
 */
final class UnhandledFutureError extends Error
{
    public function __construct(Throwable $previous, ?string $origin = null)
    {
        $message = 'Unhandled future: ' . $previous::class . ': "' . $previous->getMessage() . '". Await it, or call ignore() on it.';
        if ($origin !== null) {
            $message .= " It was created at:\n{$origin}";
        }
        parent::__construct($message, 0, $previous);
    }
}
