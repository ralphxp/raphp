<?php

declare(strict_types=1);

namespace Raphp\Async;

use Throwable;

/**
 * Thrown where an operation was cancelled. Its previous exception says why, when there is a reason: a
 * {@see TimeoutException} from a {@see TimeoutCancellation}, a {@see SignalException}, or what was given to
 * {@see DeferredCancellation::cancel()}.
 */
class CancelledException extends \Exception
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('The operation was cancelled', 0, $previous);
    }
}
