<?php

declare(strict_types=1);

namespace Raphp\Database;

/**
 * What both a {@see Database} and a {@see Transaction} answer. Parameters are always bound, never put into the SQL:
 * `?` placeholders take a list (`[42, 'ada']`), `:name` placeholders a map (`['id' => 42]`). A value is null, a
 * boolean, an integer, a float or a string. A row is keyed by column name; PHP makes a name of digits (`"1"`) an
 * integer key.
 *
 * @phpstan-type Parameters array<array-key, null|bool|int|float|string>
 * @phpstan-type Row array<array-key, mixed>
 */
interface Queries
{
    /**
     * The rows a query gives, each a map of column to value.
     *
     * @param Parameters $params
     *
     * @return list<Row>
     *
     * @throws DatabaseException
     */
    public function query(string $sql, array $params = []): array;

    /**
     * The first row, or null when there is none.
     *
     * @param Parameters $params
     *
     * @return Row|null
     *
     * @throws DatabaseException
     */
    public function first(string $sql, array $params = []): ?array;

    /**
     * The first column of the first row, or null when there is no row.
     *
     * @param Parameters $params
     *
     * @throws DatabaseException
     */
    public function value(string $sql, array $params = []): mixed;

    /**
     * Runs a statement that changes rows; returns how many it changed.
     *
     * @param Parameters $params
     *
     * @throws DatabaseException
     */
    public function execute(string $sql, array $params = []): int;
}
