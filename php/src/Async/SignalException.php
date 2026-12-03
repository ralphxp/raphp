<?php

declare(strict_types=1);

namespace Raphp\Async;

/**
 * The reason a {@see SignalCancellation} gives: the previous exception of the {@see CancelledException} it throws.
 *
 * **Bridge (until P10.12):** extends Amp's.
 */
class SignalException extends \Amp\SignalException
{
    public function __construct(string $message = 'Operation cancelled by signal')
    {
        parent::__construct($message);
    }
}
