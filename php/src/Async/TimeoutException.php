<?php

declare(strict_types=1);

namespace Raphp\Async;

/**
 * The reason a {@see TimeoutCancellation} gives: the previous exception of the {@see CancelledException} it throws.
 */
class TimeoutException extends \Exception
{
    public function __construct(string $message = 'Operation timed out')
    {
        parent::__construct($message);
    }
}
