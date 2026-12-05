<?php

declare(strict_types=1);

namespace Raphp\Database;

use RuntimeException;
use Throwable;

/**
 * A database error (plan P11.2, D102): what the server refused, with its SQLSTATE (`23505` a unique violation,
 * `40001` a serialization failure, `08006` a lost connection), or what the database workers could not do.
 *
 * The message is the server's primary message only. What PostgreSQL adds below it (`DETAIL`, which names the values
 * of a violated key, `HINT`, `CONTEXT`) is never sent from the worker, and in data errors (SQLSTATE class 22) the
 * quoted input is masked: a value may be a secret.
 */
final class DatabaseException extends RuntimeException
{
    /** The SQLSTATE of errors that are not the server's (a pool that is not there, a call that timed out). */
    public const string NO_SQLSTATE = '';

    public function __construct(string $message, private readonly string $sqlState = self::NO_SQLSTATE, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /** The five-character SQLSTATE, or `''` when the error is not the server's. */
    public function sqlState(): string
    {
        return $this->sqlState;
    }

    /** Whether running the transaction again may succeed: a serialization failure or a deadlock. */
    public function isRetryable(): bool
    {
        return \in_array($this->sqlState, ['40001', '40P01'], true);
    }
}
