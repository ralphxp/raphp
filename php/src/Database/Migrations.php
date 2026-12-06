<?php

declare(strict_types=1);

namespace Raphp\Database;

use Closure;
use PDO;
use PDOException;

/**
 * Migrations (plan P11.8): the changes to a database's schema, as SQL files run in order and recorded in the database.
 * `raphp migrate`, `raphp migrate:status` and `raphp migrate:rollback` use it.
 *
 * A migration is one file in the migrations folder (`database/migrations/` in the template), named so that the order of
 * the names is the order to run them in (`2026_12_06_093000_create_notes.sql`). It holds the change and what undoes it:
 *
 * ```sql
 * -- up
 * CREATE TABLE notes (id bigserial PRIMARY KEY, title text NOT NULL);
 * CREATE INDEX notes_title ON notes (title);
 *
 * -- down
 * DROP TABLE notes;
 * ```
 *
 * - Each migration runs in a transaction of its own, recorded in the same transaction in the table `raphp_migrations`
 *   (name, batch, when): it is applied whole or not at all. (So a statement PostgreSQL refuses in a transaction, such
 *   as `CREATE INDEX CONCURRENTLY`, cannot be in a migration.)
 * - {@see self::migrate()} applies every migration not yet recorded, in the order of the names, as one batch;
 *   {@see self::rollback()} undoes the last batch, or the last few migrations, newest first.
 * - Two runs at once, from two machines, wait for each other: the runs hold a PostgreSQL advisory lock.
 *
 * It connects by itself, once, for the time of the command; the server and its database workers have no part in it.
 */
final class Migrations
{
    /** The table that records the migrations applied. */
    public const string TABLE = 'raphp_migrations';

    /** The advisory lock the runs hold ("raphp" in ASCII). */
    private const int LOCK = 0x7261706870;

    private ?PDO $pdo = null;

    /**
     * @param Closure(): PDO $connect opens the connection, when it is first needed
     * @param string $directory the folder of the migrations
     */
    public function __construct(
        private readonly Closure $connect,
        public readonly string $directory,
    ) {}

    /** The migrations of `$directory`, on the database `$config` names. */
    public static function of(DatabaseConfig $config, string $directory): self
    {
        return new self(static function () use ($config): PDO {
            try {
                return new PDO($config->dsn, $config->user, $config->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            } catch (PDOException $e) {
                throw self::error('cannot connect to the database: ', $e); // the DSN may hold a password: never in the message
            }
        }, $directory);
    }

    /**
     * Applies the migrations not yet applied, in the order of their names, as one batch.
     *
     * @param (Closure(string, float): void)|null $applied told each migration's name, and the seconds it took, once it is applied
     *
     * @return list<string> the migrations applied, in order; none when the database is up to date
     *
     * @throws DatabaseException when a migration fails (it is undone; the ones before it stay applied), or the database cannot be reached
     * @throws MigrationException when a file is not a migration
     */
    public function migrate(?Closure $applied = null): array
    {
        $files = $this->files();
        $parsed = [];
        foreach ($files as $name => $file) {
            $parsed[$name] = self::parse($file);
        }

        return $this->locked(function (PDO $pdo) use ($parsed, $applied): array {
            $done = $this->recorded($pdo);
            $pending = array_diff_key($parsed, $done);
            $batch = max([0, ...array_column($done, 'batch')]) + 1;
            $names = [];
            foreach ($pending as $name => [$up]) {
                $name = (string) $name;
                $started = hrtime(true);
                $this->transaction($pdo, $name, $up, 'INSERT INTO ' . self::TABLE . ' (name, batch) VALUES (?, ?)', [$name, $batch]);
                $names[] = $name;
                if ($applied !== null) {
                    $applied($name, (hrtime(true) - $started) / 1e9);
                }
            }

            return $names;
        });
    }

    /**
     * Undoes the last batch, or the last `$steps` migrations, newest first.
     *
     * @param int|null $steps how many migrations to undo; null: the last batch
     * @param (Closure(string, float): void)|null $undone told each migration's name, and the seconds it took, once it is undone
     *
     * @return list<string> the migrations undone, in the order they were undone
     *
     * @throws DatabaseException when undoing one fails (it stays applied; the ones before it stay undone)
     * @throws MigrationException when a migration to undo has no file, or no `-- down` part; nothing is undone then
     */
    public function rollback(?int $steps = null, ?Closure $undone = null): array
    {
        if ($steps !== null && $steps < 1) {
            throw new MigrationException('the number of migrations to roll back is 1 or more');
        }
        $files = $this->files();

        return $this->locked(function (PDO $pdo) use ($steps, $files, $undone): array {
            $done = $this->recorded($pdo);
            uksort($done, static fn(int|string $a, int|string $b): int => $done[$a]['batch'] === $done[$b]['batch'] ? strcmp((string) $b, (string) $a) : $done[$b]['batch'] <=> $done[$a]['batch']); // newest first; names as strings
            $last = $done === [] ? 0 : max(array_column($done, 'batch'));
            $chosen = $steps === null ? array_keys(array_filter($done, static fn(array $row): bool => $row['batch'] === $last)) : \array_slice(array_keys($done), 0, $steps);
            $downs = [];
            foreach ($chosen as $name) {
                $name = (string) $name;
                if (!isset($files[$name])) {
                    throw new MigrationException("{$name} is applied, but its file is not in {$this->directory}: nothing was rolled back");
                }
                [, $down] = self::parse($files[$name]);
                if ($down === null) {
                    throw new MigrationException("{$name} has no \"-- down\" part, so it cannot be undone: nothing was rolled back");
                }
                $downs[] = [$name, $down];
            }
            $names = [];
            foreach ($downs as [$name, $down]) {
                $started = hrtime(true);
                $this->transaction($pdo, $name, $down, 'DELETE FROM ' . self::TABLE . ' WHERE name = ?', [$name]);
                $names[] = $name;
                if ($undone !== null) {
                    $undone($name, (hrtime(true) - $started) / 1e9);
                }
            }

            return $names;
        });
    }

    /**
     * Every migration, of the folder and of the database, in the order of their names.
     *
     * @return list<array{name: string, batch: ?int, appliedAt: ?string, file: bool}> `batch` and `appliedAt` (UTC,
     *                                                                                  `YYYY-MM-DD HH:MM:SS`) null for one
     *                                                                                  not applied; `file` false for one
     *                                                                                  applied whose file is gone
     *
     * @throws DatabaseException when the database cannot be reached
     * @throws MigrationException when the folder cannot be read
     */
    public function status(): array
    {
        $files = $this->files();
        $done = $this->recorded($this->pdo());
        $names = array_unique([...array_keys($files), ...array_keys($done)]);
        sort($names, SORT_STRING);
        $rows = [];
        foreach ($names as $name) {
            $name = (string) $name;
            $rows[] = ['name' => $name, 'batch' => $done[$name]['batch'] ?? null, 'appliedAt' => $done[$name]['at'] ?? null, 'file' => isset($files[$name])];
        }

        return $rows;
    }

    /**
     * The SQL of a migration file: the part after `-- up`, and the part after `-- down` (null when there is none, or
     * it holds nothing). Before `-- up`, only comments and blank lines.
     *
     * @return array{string, ?string}
     *
     * @throws MigrationException when the file cannot be read, has no `-- up` part, or has them out of order
     */
    public static function parse(string $file): array
    {
        $sql = @file_get_contents($file);
        if ($sql === false) {
            throw new MigrationException("{$file} cannot be read");
        }
        $parts = preg_split('/^[ \t]*--[ \t]*(up|down)[ \t]*\r?$/mi', $sql, -1, PREG_SPLIT_DELIM_CAPTURE);
        $parts = $parts === false ? [$sql] : $parts;
        $markers = array_map(strtolower(...), array_values(array_filter($parts, static fn(int $i): bool => $i % 2 === 1, ARRAY_FILTER_USE_KEY)));
        $usage = 'a migration is a line "-- up", the SQL of the change, then a line "-- down" and the SQL that undoes it';
        if ($markers === [] || $markers[0] !== 'up' || \count($markers) > 2 || ($markers[1] ?? 'down') !== 'down') {
            throw new MigrationException("{$file}: {$usage}");
        }
        if (self::code($parts[0]) !== '') {
            throw new MigrationException("{$file}: SQL before the \"-- up\" line; {$usage}");
        }
        $up = trim($parts[2]);
        if (self::code($up) === '') {
            throw new MigrationException("{$file}: the \"-- up\" part holds no SQL");
        }
        $down = trim($parts[4] ?? '');

        return [$up, self::code($down) === '' ? null : $down];
    }

    /**
     * The migration files by name, in the order of the names.
     *
     * @return array<array-key, string> a name of digits (`10.sql`) is an integer key, as PHP makes it
     *
     * @throws MigrationException when the folder is not there
     */
    public function files(): array
    {
        if (!is_dir($this->directory)) {
            throw new MigrationException("there is no folder {$this->directory} for the migrations");
        }
        $files = [];
        $entries = scandir($this->directory, SCANDIR_SORT_NONE);
        foreach ($entries === false ? [] : $entries as $entry) {
            if (str_ends_with($entry, '.sql') && $entry !== '.sql' && is_file("{$this->directory}/{$entry}")) {
                $files[substr($entry, 0, -4)] = "{$this->directory}/{$entry}";
            }
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * @template T
     *
     * @param Closure(PDO): T $work
     *
     * @return T
     */
    private function locked(Closure $work): mixed
    {
        $pdo = $this->pdo();
        $this->run(static fn() => $pdo->query('SELECT pg_advisory_lock(' . self::LOCK . ')'), 'cannot take the migrations\' lock: ');

        try {
            $this->run(static fn() => $pdo->exec('CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (name text PRIMARY KEY, batch integer NOT NULL, applied_at timestamptz NOT NULL DEFAULT now())'), 'cannot make the table ' . self::TABLE . ': ');

            return $work($pdo);
        } finally {
            try {
                $pdo->query('SELECT pg_advisory_unlock(' . self::LOCK . ')');
            } catch (PDOException) {
                // a lost connection has let the lock go
            }
        }
    }

    /**
     * Runs a migration's SQL and records it, in one transaction.
     *
     * @param list<int|string> $params
     */
    private function transaction(PDO $pdo, string $name, string $sql, string $record, array $params): void
    {
        try {
            $pdo->beginTransaction();
            $pdo->exec($sql);
            $pdo->prepare($record)->execute($params);
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (PDOException) {
                    // the connection is gone, and the transaction with it
                }
            }

            throw self::error("{$name}: ", $e);
        }
    }

    /** @return array<array-key, array{batch: int, at: string}> by name (a name of digits is an integer key) */
    private function recorded(PDO $pdo): array
    {
        $rows = $this->run(static function () use ($pdo): array {
            $exists = $pdo->query('SELECT (to_regclass(' . $pdo->quote(self::TABLE) . ') IS NOT NULL)::int');
            if ($exists === false || (int) $exists->fetchColumn() !== 1) {
                return [];
            }
            $statement = $pdo->query('SELECT name, batch, to_char(applied_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD HH24:MI:SS\') AS at FROM ' . self::TABLE);

            return $statement === false ? [] : $statement->fetchAll(PDO::FETCH_ASSOC);
        }, 'cannot read the migrations applied: ');
        $done = [];
        foreach ($rows as $row) {
            if (\is_array($row) && \is_string($row['name'] ?? null) && \is_int($row['batch'] ?? null) && \is_string($row['at'] ?? null)) {
                $done[$row['name']] = ['batch' => $row['batch'], 'at' => $row['at']];
            }
        }

        return $done;
    }

    private function pdo(): PDO
    {
        return $this->pdo ??= ($this->connect)();
    }

    /**
     * @template T
     *
     * @param Closure(): T $call
     *
     * @return T
     */
    private function run(Closure $call, string $prefix): mixed
    {
        try {
            return $call();
        } catch (PDOException $e) {
            throw self::error($prefix, $e);
        }
    }

    /** The server's first line only: what follows (`DETAIL`) may name the values of rows. */
    private static function error(string $prefix, PDOException $e): DatabaseException
    {
        $state = \is_string($e->errorInfo[0] ?? null) ? $e->errorInfo[0] : (preg_match('/\ASQLSTATE\[([0-9A-Z]{5})\]/', $e->getMessage(), $m) === 1 ? $m[1] : DatabaseException::NO_SQLSTATE);
        $detail = $e->errorInfo[2] ?? null;
        $text = \is_string($detail) && $detail !== '' ? $detail : (string) preg_replace('/\ASQLSTATE\[[0-9A-Z]{5}\]\s*(\[\d+\])?\s*/', '', $e->getMessage());
        $first = (string) preg_replace('/\A(ERROR|FATAL|PANIC):\s+/', '', trim(explode("\n", $text)[0]));

        return new DatabaseException($prefix . ($first === '' ? 'the database refused the call' : $first), $state, $e);
    }

    /** SQL without its comments and blank space: empty when there is none. */
    private static function code(string $sql): string
    {
        return trim((string) preg_replace(['/--[^\n]*/', '#/\*.*?\*/#s'], '', $sql));
    }
}
