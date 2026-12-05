<?php

declare(strict_types=1);

namespace Raphp\Database;

use Closure;
use Raphp\Core\App\AppWorker;
use Raphp\Database\Internal\Calls;
use Raphp\Error\RpcException;
use Raphp\Rpc\HandlerRegistry;
use Raphp\Supervisor\Supervisor;
use Throwable;

/**
 * A database for the master (plan P11.2, D102): every query runs in a pool of database workers ({@see PdoHandlers}),
 * so a slow query holds only the worker running it, never the server's event loop.
 *
 * ```php
 * $notes = $db->query('SELECT id, title FROM notes WHERE owner = ? ORDER BY id', [$userId]);
 * $count = $db->value('SELECT count(*) FROM notes');
 * $db->transaction(static function (Transaction $tx) use ($from, $to, $amount): void {
 *     $tx->execute('UPDATE accounts SET balance = balance - ? WHERE id = ?', [$amount, $from]);
 *     $tx->execute('UPDATE accounts SET balance = balance + ? WHERE id = ?', [$amount, $to]);
 * });
 * ```
 *
 * The queries of a transaction all reach one worker, held by a supervisor lease from `BEGIN` to the end.
 */
final class Database implements Queries
{
    use Calls;

    /**
     * @param string $pool the database workers' name, as declared to the supervisor
     * @param float|null $timeout seconds a call may take once a worker has it; null: no limit
     */
    public function __construct(
        private readonly Supervisor $supervisor,
        private readonly string $pool = 'db',
        private readonly ?float $timeout = 30.0,
    ) {}

    /**
     * The pool of database workers for an application, each running {@see PdoHandlers} on `$config`'s database.
     * {@see \Raphp\Core\App\AppBuilder::withDatabase()} declares it from `config/database.php`.
     */
    public static function worker(DatabaseConfig $config, string $name = 'db'): AppWorker
    {
        return new AppWorker($name, static function (HandlerRegistry $handlers) use ($config): void {
            (new PdoHandlers($config->dsn, $config->user, $config->password))->register($handlers);
        }, pool: $config->workers);
    }

    /**
     * Runs `$work` in a transaction: committed when it returns, rolled back when it throws (the exception goes on).
     * Every query of `$work` must go through the transaction it is given.
     *
     * @template T
     *
     * @param Closure(Transaction): T $work
     *
     * @return T
     *
     * @throws DatabaseException when the transaction cannot begin or commit (a retryable failure says so:
     *                           {@see DatabaseException::isRetryable()})
     */
    public function transaction(Closure $work): mixed
    {
        try {
            $lease = $this->supervisor->lease($this->pool);
        } catch (RpcException $e) {
            throw self::databaseError($e, $this->pool);
        }
        try {
            $transaction = new Transaction($lease, $this->pool, $this->timeout, bin2hex(random_bytes(8)));
            $transaction->begin();
            try {
                $result = $work($transaction);
            } catch (Throwable $e) {
                $transaction->rollBackQuietly();

                throw $e;
            }
            $transaction->commit();

            return $result;
        } finally {
            $lease->release();
        }
    }

    /** @param array<string, mixed> $params */
    private function call(string $method, array $params): mixed
    {
        try {
            return $this->supervisor->call($this->pool, $method, $params, $this->timeout);
        } catch (RpcException $e) {
            throw self::databaseError($e, $this->pool);
        }
    }
}
