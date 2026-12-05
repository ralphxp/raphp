<?php

declare(strict_types=1);

namespace Raphp\Database;

use Closure;
use PDO;
use PDOException;
use PDOStatement;
use Raphp\Error\ApplicationException;
use Raphp\Rpc\HandlerRegistry;
use Raphp\Rpc\RpcRequest;

/**
 * The database worker's side (plan P11.2, D102): one PDO connection, opened when first needed, and the methods the
 * master's {@see Database} calls. The worker runs one call at a time, so its event loop waiting on PDO holds nobody
 * else: the master and the other workers go on.
 *
 * - Statements are prepared by the server (no emulation) and kept, up to {@see self::STATEMENTS}, for the next call
 *   with the same SQL. Values keep their types (`int`, `bool`, `float`; `numeric` as a string).
 * - A connection that is lost is opened again, and a call outside a transaction is run once more on it; inside a
 *   transaction the transaction is lost, and said so (SQLSTATE `08006`).
 * - Each call says which transaction it belongs to. A call outside any while this connection is still in one (its
 *   caller went away without a commit or a rollback) rolls that one back first, so nobody inherits it.
 * - Errors go back as `E_APP_DATABASE` with the SQLSTATE: the server's primary message only (see
 *   {@see DatabaseException}).
 */
final class PdoHandlers
{
    /** How many prepared statements a connection keeps. */
    public const int STATEMENTS = 128;

    /** The application error code of database errors. */
    public const string ERROR = 'E_APP_DATABASE';

    private ?PDO $pdo = null;

    /** @var array<string, PDOStatement> by SQL, the least recently used first */
    private array $statements = [];

    /** The transaction this connection is in, or null. */
    private ?string $transaction = null;

    /**
     * @param array<int, mixed> $options PDO attributes added to Raphp's (errors as exceptions, no emulated prepares,
     *                                   values not turned into strings)
     * @param (Closure(): PDO)|null $connect how to open the connection instead (tests)
     */
    public function __construct(
        private readonly string $dsn,
        #[\SensitiveParameter]
        private readonly ?string $user = null,
        #[\SensitiveParameter]
        private readonly ?string $password = null,
        private readonly array $options = [],
        private readonly ?Closure $connect = null,
    ) {}

    /** Adds `db.query`, `db.execute`, `db.begin`, `db.commit` and `db.rollback` to a worker's handlers. */
    public function register(HandlerRegistry $handlers): void
    {
        $handlers->register('db.query', fn(RpcRequest $request): array => $this->run($request, static fn(PDOStatement $statement): array => $statement->fetchAll(PDO::FETCH_ASSOC)));
        $handlers->register('db.execute', fn(RpcRequest $request): int => $this->run($request, static fn(PDOStatement $statement): int => $statement->rowCount()));
        $handlers->register('db.begin', fn(RpcRequest $request): null => $this->begin($request));
        $handlers->register('db.commit', fn(RpcRequest $request): null => $this->end($request, commit: true));
        $handlers->register('db.rollback', fn(RpcRequest $request): null => $this->end($request, commit: false));
    }

    /**
     * @template T
     *
     * @param Closure(PDOStatement): T $result
     *
     * @return T
     */
    private function run(RpcRequest $request, Closure $result): mixed
    {
        $sql = $request->params['sql'] ?? null;
        $parameters = $request->params['params'] ?? [];
        if (!\is_string($sql) || $sql === '' || !\is_array($parameters)) {
            throw new ApplicationException(self::ERROR, 'a query is a non-empty SQL string and an array of parameters', ['sqlstate' => '']);
        }
        $transaction = self::transactionOf($request);
        $this->enter($transaction);

        for ($attempt = 1; ; $attempt++) {
            try {
                $statement = $this->statement($sql);
                self::bind($statement, $parameters);
                $statement->execute();
                return $result($statement); // every row is fetched: nothing is left on the connection
            } catch (PDOException $e) {
                if (self::isLostConnection($e)) {
                    $this->forget();
                    if ($transaction === null && $attempt === 1) {
                        continue; // opened again, run once more: nothing of it was done
                    }
                    if ($transaction !== null) {
                        throw self::error('the connection was lost, and the transaction with it', '08006');
                    }
                }

                throw self::fromPdo($e);
            }
        }
    }

    private function begin(RpcRequest $request): null
    {
        $transaction = self::transactionOf($request);
        if ($transaction === null) {
            throw new ApplicationException(self::ERROR, 'db.begin needs a transaction id', ['sqlstate' => '']);
        }
        $this->enter(null); // a stale transaction is rolled back first
        try {
            $this->connection()->beginTransaction();
        } catch (PDOException $e) {
            if (!self::isLostConnection($e)) {
                throw self::fromPdo($e);
            }
            $this->forget();
            $this->connection()->beginTransaction(); // nothing was begun on the lost one
        }
        $this->transaction = $transaction;

        return null;
    }

    private function end(RpcRequest $request, bool $commit): null
    {
        $transaction = self::transactionOf($request);
        if ($transaction === null || $transaction !== $this->transaction) {
            throw new ApplicationException(self::ERROR, 'there is no such transaction on this connection', ['sqlstate' => '25P01']);
        }
        $this->transaction = null;
        try {
            $commit ? $this->connection()->commit() : $this->connection()->rollBack();
        } catch (PDOException $e) {
            if (self::isLostConnection($e)) {
                $this->forget();

                throw self::error('the connection was lost, and the transaction with it', '08006');
            }

            throw self::fromPdo($e);
        }

        return null;
    }

    /** Makes sure the connection is in `$transaction` (null: in none), rolling back one nobody ended. */
    private function enter(?string $transaction): void
    {
        if ($transaction === $this->transaction) {
            return;
        }
        if ($transaction !== null) {
            throw new ApplicationException(self::ERROR, 'the transaction is not open on this connection (it ended, or was lost)', ['sqlstate' => '25P01']);
        }
        $this->transaction = null;
        try {
            if ($this->pdo?->inTransaction() === true) {
                $this->pdo->rollBack();
            }
        } catch (PDOException) {
            $this->forget(); // a connection that cannot even roll back is not used again
        }
    }

    private function connection(): PDO
    {
        if ($this->pdo === null) {
            try {
                $this->pdo = $this->connect !== null ? ($this->connect)() : new PDO($this->dsn, $this->user, $this->password, $this->options + [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_STRINGIFY_FETCHES => false,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ]);
            } catch (PDOException $e) {
                // the DSN may hold a password: only the SQLSTATE and the server's first line go back
                throw self::fromPdo($e, 'cannot connect to the database: ');
            }
        }

        return $this->pdo;
    }

    private function statement(string $sql): PDOStatement
    {
        $statement = $this->statements[$sql] ?? null;
        if ($statement !== null) {
            unset($this->statements[$sql]); // to the end: the most recently used
            $this->statements[$sql] = $statement;

            return $statement;
        }
        $statement = $this->connection()->prepare($sql);
        if (\count($this->statements) >= self::STATEMENTS) {
            unset($this->statements[array_key_first($this->statements)]);
        }

        return $this->statements[$sql] = $statement;
    }

    /** @param array<array-key, mixed> $parameters */
    private static function bind(PDOStatement $statement, array $parameters): void
    {
        foreach ($parameters as $key => $value) {
            $type = match (true) {
                $value === null => PDO::PARAM_NULL,
                \is_bool($value) => PDO::PARAM_BOOL,
                \is_int($value) => PDO::PARAM_INT,
                \is_float($value), \is_string($value) => PDO::PARAM_STR,
                default => throw new ApplicationException(self::ERROR, 'a parameter is null, a boolean, an integer, a float or a string, not ' . get_debug_type($value), ['sqlstate' => '']),
            };
            $statement->bindValue(\is_int($key) ? $key + 1 : $key, \is_float($value) ? (string) $value : $value, $type);
        }
    }

    private function forget(): void
    {
        $this->statements = [];
        $this->pdo = null;
        $this->transaction = null;
    }

    private static function transactionOf(RpcRequest $request): ?string
    {
        $transaction = $request->params['tx'] ?? null;

        return \is_string($transaction) && $transaction !== '' ? $transaction : null;
    }

    private static function isLostConnection(PDOException $e): bool
    {
        $state = self::sqlState($e);

        return str_starts_with($state, '08') || \in_array($state, ['57P01', '57P02', '57P03'], true)
            || ($state === 'HY000' && preg_match('/server closed the connection|no connection to the server|terminating connection/i', $e->getMessage()) === 1);
    }

    private static function sqlState(PDOException $e): string
    {
        $state = $e->errorInfo[0] ?? null;
        if (\is_string($state) && preg_match('/\A[0-9A-Z]{5}\z/', $state) === 1) {
            return $state;
        }

        return preg_match('/SQLSTATE\[([0-9A-Z]{5})\]/', $e->getMessage(), $match) === 1 ? $match[1] : 'HY000';
    }

    private static function fromPdo(PDOException $e, string $prefix = ''): ApplicationException
    {
        $state = self::sqlState($e);
        $detail = $e->errorInfo[2] ?? null;
        $text = \is_string($detail) && $detail !== '' ? $detail : (string) preg_replace('/\ASQLSTATE\[[0-9A-Z]{5}\]\s*(\[\d+\])?\s*/', '', $e->getMessage());
        $first = trim(explode("\n", $text)[0]); // DETAIL, HINT and CONTEXT follow on their own lines
        $first = (string) preg_replace('/\A(ERROR|FATAL|PANIC):\s+/', '', $first);
        if (str_starts_with($state, '22')) {
            $first = (string) preg_replace('/"[^"]*"/', '"…"', $first); // data errors quote the input
        }

        return self::error($prefix . ($first === '' ? 'the database refused the call' : $first), $state);
    }

    /** The error sent to the master; PDO's own exception stays in this process, as its message may hold values. */
    private static function error(string $message, string $state): ApplicationException
    {
        return new ApplicationException(self::ERROR, $message, ['sqlstate' => $state]);
    }
}
