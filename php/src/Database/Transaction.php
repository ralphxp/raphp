<?php

declare(strict_types=1);

namespace Raphp\Database;

use Raphp\Database\Internal\Calls;
use Raphp\Error\RpcException;
use Raphp\Supervisor\Lease;

/**
 * The queries of one transaction, given to the closure of {@see Database::transaction()}: they all reach the worker
 * the transaction holds. It ends when the closure does; using it after that fails.
 */
final class Transaction implements Queries
{
    use Calls;

    private bool $open = false;

    /** @internal made by {@see Database::transaction()} */
    public function __construct(
        private readonly Lease $lease,
        private readonly string $pool,
        private readonly ?float $timeout,
        private readonly string $id,
    ) {}

    /** @internal */
    public function begin(): void
    {
        $this->send('db.begin', []);
        $this->open = true;
    }

    /** @internal */
    public function commit(): void
    {
        $this->open = false;
        $this->send('db.commit', []);
    }

    /**
     * Rolls back after the closure failed. A rollback that fails too is not reported: the closure's own exception is,
     * and the worker rolls a transaction nobody ended back before its next call.
     *
     * @internal
     */
    public function rollBackQuietly(): void
    {
        if (!$this->open) {
            return;
        }
        $this->open = false;
        try {
            $this->send('db.rollback', []);
        } catch (DatabaseException) {
        }
    }

    /** @param array<string, mixed> $params */
    private function call(string $method, array $params): mixed
    {
        if (!$this->open) {
            throw new DatabaseException('this transaction has ended: use the database for queries outside it');
        }

        return $this->send($method, $params);
    }

    /** @param array<string, mixed> $params */
    private function send(string $method, array $params): mixed
    {
        try {
            return $this->lease->call($method, [...$params, 'tx' => $this->id], $this->timeout);
        } catch (RpcException $e) {
            throw self::databaseError($e, $this->pool);
        }
    }
}
