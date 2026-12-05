<?php

declare(strict_types=1);

namespace Raphp\Database\Internal;

use InvalidArgumentException;
use Raphp\Database\DatabaseException;
use Raphp\Database\PdoHandlers;
use Raphp\Error\ApplicationException;
use Raphp\Error\RpcException;

/**
 * The query methods of {@see \Raphp\Database\Queries} over one way of calling a database worker.
 *
 * @internal
 *
 * @phpstan-import-type Parameters from \Raphp\Database\Queries
 * @phpstan-import-type Row from \Raphp\Database\Queries
 */
trait Calls
{
    /**
     * @param array<string, mixed> $params
     */
    abstract private function call(string $method, array $params): mixed;

    /**
     * @param Parameters $params
     *
     * @return list<Row>
     */
    public function query(string $sql, array $params = []): array
    {
        $rows = $this->call('db.query', self::statement($sql, $params));
        if (!\is_array($rows) || !array_is_list($rows)) {
            throw new DatabaseException('the database worker answered something that is not rows');
        }
        foreach ($rows as $row) {
            if (!\is_array($row)) {
                throw new DatabaseException('the database worker answered something that is not rows');
            }
        }

        return $rows;
    }

    /**
     * @param Parameters $params
     *
     * @return Row|null
     */
    public function first(string $sql, array $params = []): ?array
    {
        return $this->query($sql, $params)[0] ?? null;
    }

    /** @param Parameters $params */
    public function value(string $sql, array $params = []): mixed
    {
        $row = $this->first($sql, $params);

        return $row === null ? null : (array_values($row)[0] ?? null); // a row may have no columns: `SELECT FROM t`
    }

    /** @param Parameters $params */
    public function execute(string $sql, array $params = []): int
    {
        $count = $this->call('db.execute', self::statement($sql, $params));
        if (!\is_int($count)) {
            throw new DatabaseException('the database worker answered something that is not a count of rows');
        }

        return $count;
    }

    /**
     * @param array<array-key, mixed> $params
     *
     * @return array{sql: string, params: array<array-key, mixed>}
     */
    private static function statement(string $sql, array $params): array
    {
        if (trim($sql) === '') {
            throw new InvalidArgumentException('a query needs SQL');
        }
        foreach ($params as $value) {
            if ($value !== null && !\is_scalar($value)) {
                throw new InvalidArgumentException('a parameter is null, a boolean, an integer, a float or a string, not ' . get_debug_type($value));
            }
        }

        return ['sql' => $sql, 'params' => $params];
    }

    /** A worker's error as a {@see DatabaseException}, with its SQLSTATE when the server gave one. */
    private static function databaseError(RpcException $error, string $pool): DatabaseException
    {
        if ($error instanceof ApplicationException && $error->wireCode() === PdoHandlers::ERROR) {
            $data = $error->data;
            $state = \is_array($data) && \is_string($data['sqlstate'] ?? null) ? $data['sqlstate'] : DatabaseException::NO_SQLSTATE;

            return new DatabaseException($error->getMessage(), $state, $error);
        }

        return new DatabaseException("the database workers \"{$pool}\" could not answer: " . $error->getMessage(), DatabaseException::NO_SQLSTATE, $error);
    }
}
