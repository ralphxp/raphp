<?php

declare(strict_types=1);

namespace Raphp\Async;

use Exception;
use Throwable;

/**
 * Several futures failed where one success was wanted ({@see awaitAny()}, {@see awaitAnyN()}). Each failure is kept,
 * under the key its future had.
 */
final class CompositeException extends Exception
{
    /** @param array<array-key, Throwable> $reasons */
    public function __construct(private readonly array $reasons)
    {
        $message = sprintf('%d operations failed:', count($reasons));
        foreach ($reasons as $key => $reason) {
            $message .= "\n[{$key}] " . $reason::class . ($reason->getMessage() === '' ? '' : ': ' . $reason->getMessage());
        }
        parent::__construct($message);
    }

    /** @return array<array-key, Throwable> */
    public function getReasons(): array
    {
        return $this->reasons;
    }
}
