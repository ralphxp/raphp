<?php

declare(strict_types=1);

namespace Raphp\Async;

use Throwable;

/**
 * Thrown where an operation was cancelled. Its previous exception says why, when there is a reason: a
 * {@see TimeoutException} from a {@see TimeoutCancellation}, a {@see SignalException}, or what was given to
 * {@see DeferredCancellation::cancel()}.
 *
 * **Bridge (until P10.12):** extends Amp's, so the Amp packages not yet replaced recognise it. A cancellation Amp makes
 * itself throws Amp's own exception; the files that call Amp convert it with `Internal\AmpBridge::exception()`.
 */
class CancelledException extends \Amp\CancelledException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct($previous);
    }
}
