<?php

declare(strict_types=1);

namespace Raphp\Tests\Database;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;

use function Raphp\Async\async;
use function Raphp\Async\delay;

use Raphp\Async\TimeoutCancellation;
use Raphp\Database\Database;
use Raphp\Database\DatabaseException;
use Raphp\Database\PdoHandlers;
use Raphp\Database\Transaction;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Supervisor\RestartPolicy;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\PostgresServer;
use Raphp\Tests\Support\WorkerFixture;
use RuntimeException;
use Throwable;

/**
 * The database (plan P11.2b, D102): a private PostgreSQL, database workers started by a real supervisor, and the
 * master's {@see Database} calling them.
 */
#[Group('slow')]
final class DatabaseTest extends AsyncTestCase
{
    private static ?PostgresServer $server = null;

    private Supervisor $supervisor;

    private Database $db;

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::$server ??= PostgresServer::start();
        $this->supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), new NullLogger()), new NullLogger());
        $this->db = new Database($this->supervisor, timeout: 10.0);
    }

    protected function tearDown(): void
    {
        try {
            $this->supervisor->stop(0.5);
        } catch (Throwable) {
            // not started
        }
        parent::tearDown();
    }

    public function testReadsAndWritesWithTypesAndParameters(): void
    {
        $this->start(pool: 2);
        $this->db->execute('DROP TABLE IF EXISTS notes');
        $this->db->execute('CREATE TABLE notes (id serial PRIMARY KEY, title text NOT NULL, done boolean NOT NULL, score float8, price numeric(6,2), body text)');

        self::assertSame(1, $this->db->execute('INSERT INTO notes (title, done, score, price, body) VALUES (?, ?, ?, ?, ?)', ['one', false, 1.5, '12.30', null]));
        self::assertSame(1, $this->db->execute('INSERT INTO notes (title, done, score, price, body) VALUES (:title, :done, :score, :price, :body)', ['title' => 'two', ':done' => true, 'score' => null, 'price' => '0.05', 'body' => "it's \"quoted\""]));

        self::assertSame([
            ['id' => 1, 'title' => 'one', 'done' => false, 'score' => 1.5, 'price' => '12.30', 'body' => null],
            ['id' => 2, 'title' => 'two', 'done' => true, 'score' => null, 'price' => '0.05', 'body' => "it's \"quoted\""],
        ], $this->db->query('SELECT * FROM notes ORDER BY id'));
        self::assertSame(['title' => 'two'], $this->db->first('SELECT title FROM notes WHERE done = ?', [true]));
        self::assertNull($this->db->first('SELECT title FROM notes WHERE id = ?', [99]));
        self::assertSame(2, $this->db->value('SELECT count(*) FROM notes'));
        self::assertNull($this->db->value('SELECT title FROM notes WHERE id = ?', [99]));
        self::assertSame([[], []], $this->db->query('SELECT FROM notes'), 'PostgreSQL rows may have no columns');
        self::assertNull($this->db->value('SELECT FROM notes'));
        self::assertSame(2, $this->db->execute('UPDATE notes SET done = NOT done'));
        self::assertSame(0, $this->db->execute('DELETE FROM notes WHERE id > ?', [10]));
        self::assertSame(['1' => 'digits'], $this->db->first('SELECT ? AS "1"', ['digits']), 'a column named by digits is a string key');
        // the same SQL again: the kept statement, and its values bound afresh
        self::assertSame(['one'], array_column($this->db->query('SELECT title FROM notes WHERE id = ?', [1]), 'title'));
        self::assertSame(['two'], array_column($this->db->query('SELECT title FROM notes WHERE id = ?', [2]), 'title'));
    }

    public function testPreparedStatementsAreKeptAndTheLeastRecentlyUsedGoesFirst(): void
    {
        $this->start(pool: 1);
        // the statement's server-side name, asked by that statement itself: a new name means it was prepared again
        $kept = 'SELECT name FROM pg_prepared_statements WHERE statement = ?';
        $asPrepared = str_replace('?', '$1', $kept); // PDO numbers the placeholders for the server
        $name = $this->db->value($kept, [$asPrepared]);
        self::assertIsString($name, 'prepared by the server');
        self::assertSame($name, $this->db->value($kept, [$asPrepared]), 'and kept');

        for ($i = 1; $i < PdoHandlers::STATEMENTS; $i++) {
            $this->db->value("SELECT {$i}");
        }
        self::assertSame($name, $this->db->value($kept, [$asPrepared]), 'used again: now the most recent');
        $this->db->value('SELECT 1000'); // a full cache: the least recently used goes, "SELECT 1"

        self::assertSame($name, $this->db->value($kept, [$asPrepared]), 'not the one used lately');
        self::assertNull($this->db->value($kept, ['SELECT 1']), 'the least recently used was closed');
        self::assertSame(PdoHandlers::STATEMENTS, $this->db->value('SELECT count(*) FROM pg_prepared_statements'));
    }

    public function testTwoWorkersRunTwoQueriesAtOnce(): void
    {
        $this->start(pool: 2);
        $started = microtime(true);
        $backends = [
            async(fn(): mixed => $this->db->value('SELECT pg_backend_pid() FROM pg_sleep(0.4)')),
            async(fn(): mixed => $this->db->value('SELECT pg_backend_pid() FROM pg_sleep(0.4)')),
        ];
        $pids = [$backends[0]->await(), $backends[1]->await()];
        $elapsed = microtime(true) - $started;

        self::assertNotSame($pids[0], $pids[1], 'two connections, one per worker');
        self::assertLessThan(0.75, $elapsed, 'side by side, not one after the other');
    }

    public function testASlowQueryHoldsNeitherTheMasterNorTheOtherWorker(): void
    {
        $this->start(pool: 2);
        $this->db->value('SELECT 1'); // both connections need not be open yet; one is enough to measure from

        $slow = async(fn(): mixed => $this->db->value('SELECT 1 FROM pg_sleep(1.0)'));
        delay(0.05);

        // the master's loop: ticks of 10 ms keep coming while the slow query runs
        $longestGap = 0.0;
        $ticker = async(static function () use (&$longestGap): void {
            $last = microtime(true);
            for ($i = 0; $i < 30; $i++) {
                delay(0.01);
                $now = microtime(true);
                $longestGap = max($longestGap, $now - $last);
                $last = $now;
            }
        });
        // the other worker: a quick query is answered at once
        $asked = microtime(true);
        self::assertSame(2, $this->db->value('SELECT 2'));
        $quick = microtime(true) - $asked;
        $ticker->await();

        self::assertFalse($slow->isComplete(), 'the slow query is still running');
        self::assertLessThan(0.3, $quick, 'the quick query did not wait for the slow one');
        self::assertLessThan(0.1, $longestGap, 'the master loop was never held');
        self::assertSame(1, $slow->await());
    }

    public function testATransactionCommitsWhenItReturnsAndRollsBackWhenItThrows(): void
    {
        $this->start(pool: 2);
        $this->db->execute('DROP TABLE IF EXISTS accounts');
        $this->db->execute('CREATE TABLE accounts (id int PRIMARY KEY, balance int NOT NULL CHECK (balance >= 0))');
        $this->db->execute('INSERT INTO accounts VALUES (1, 100), (2, 0)');

        $kept = null;
        $result = $this->db->transaction(static function (Transaction $tx) use (&$kept): string {
            $kept = $tx;
            $tx->execute('UPDATE accounts SET balance = balance - ? WHERE id = ?', [30, 1]);
            $tx->execute('UPDATE accounts SET balance = balance + ? WHERE id = ?', [30, 2]);
            self::assertSame(70, $tx->value('SELECT balance FROM accounts WHERE id = 1'), 'the transaction sees its own writes');

            return 'moved';
        });
        self::assertSame('moved', $result);
        self::assertSame([70, 30], array_column($this->db->query('SELECT balance FROM accounts ORDER BY id'), 'balance'));

        $thrown = $this->thrown(fn(): mixed => $this->db->transaction(function (Transaction $tx): void {
            $tx->execute('UPDATE accounts SET balance = 0 WHERE id = 1');
            self::assertSame(70, $this->db->value('SELECT balance FROM accounts WHERE id = 1'), 'others do not see it before the commit');

            throw new RuntimeException('changed my mind');
        }));
        self::assertInstanceOf(RuntimeException::class, $thrown, 'the exception goes on');
        self::assertSame('changed my mind', $thrown->getMessage());
        $other = self::server()->pdo();
        $other->exec("SET lock_timeout = '2s'");
        self::assertSame(1, $other->exec('UPDATE accounts SET balance = balance WHERE id = 1'), 'rolled back at once: the row lock is gone before the worker is called again');
        self::assertSame([70, 30], array_column($this->db->query('SELECT balance FROM accounts ORDER BY id'), 'balance'), 'rolled back');

        try {
            $this->db->transaction(static function (Transaction $tx): void {
                $tx->execute('UPDATE accounts SET balance = balance + 5 WHERE id = 2');
                $tx->execute('UPDATE accounts SET balance = balance - 500 WHERE id = 1');
            });
            self::fail('the CHECK fails');
        } catch (DatabaseException $e) {
            self::assertSame('23514', $e->sqlState());
        }
        self::assertSame([70, 30], array_column($this->db->query('SELECT balance FROM accounts ORDER BY id'), 'balance'), 'nothing of it was kept');

        self::assertInstanceOf(Transaction::class, $kept);
        try {
            $kept->value('SELECT 1');
            self::fail('a transaction that has ended takes no queries');
        } catch (DatabaseException $e) {
            self::assertStringContainsString('has ended', $e->getMessage());
        }
    }

    public function testATransactionNobodyEndedIsRolledBackBeforeTheNextCall(): void
    {
        $this->start(pool: 1);
        $this->db->execute('DROP TABLE IF EXISTS left_open');
        $this->db->execute('CREATE TABLE left_open (id int)');

        $lease = $this->supervisor->lease('db', timeout: 5.0);
        $lease->call('db.begin', ['tx' => 'gone']);
        $lease->call('db.execute', ['sql' => 'INSERT INTO left_open VALUES (1)', 'params' => [], 'tx' => 'gone']);
        $lease->release(); // its caller went away: no commit, no rollback

        self::assertSame(0, $this->db->value('SELECT count(*) FROM left_open'), 'not committed, and not inherited');
        self::assertSame(1, $this->db->execute('INSERT INTO left_open VALUES (2)'));
        $seen = self::server()->pdo()->query('SELECT id FROM left_open');
        self::assertNotFalse($seen);
        self::assertSame([2], $seen->fetchAll(\PDO::FETCH_COLUMN), 'the next call is in no transaction: its write is seen by another connection at once');

        $lease = $this->supervisor->lease('db', timeout: 5.0);
        $lease->call('db.begin', ['tx' => 'gone too']);
        $lease->call('db.execute', ['sql' => 'INSERT INTO left_open VALUES (3)', 'params' => [], 'tx' => 'gone too']);
        $lease->release();
        $this->db->transaction(static fn(Transaction $tx): int => $tx->execute('INSERT INTO left_open VALUES (4)'));
        self::assertSame([2, 4], array_column($this->db->query('SELECT id FROM left_open ORDER BY id'), 'id'), 'a new transaction begins after the stale one is rolled back');

        try {
            $this->supervisor->call('db', 'db.execute', ['sql' => 'SELECT 1', 'params' => [], 'tx' => 'gone'], 5.0);
            self::fail('the ended transaction is not there');
        } catch (Throwable $e) {
            self::assertStringContainsString('not open on this connection', $e->getMessage());
        }
        try {
            $this->supervisor->call('db', 'db.commit', ['tx' => 'other'], 5.0);
            self::fail('no such transaction');
        } catch (Throwable $e) {
            self::assertStringContainsString('no such transaction', $e->getMessage());
        }
    }

    public function testErrorsCarryTheSqlStateAndNoValues(): void
    {
        $this->start(pool: 1);
        $this->db->execute('DROP TABLE IF EXISTS users');
        $this->db->execute('CREATE TABLE users (email text UNIQUE)');
        $this->db->execute('INSERT INTO users VALUES (?)', ['ana@example.test']);

        $error = $this->failure(fn() => $this->db->execute('INSERT INTO users VALUES (?)', ['ana@example.test']));
        self::assertSame('23505', $error->sqlState());
        self::assertStringContainsString('duplicate key value violates unique constraint', $error->getMessage());
        self::assertStringNotContainsString('ana@example.test', $error->getMessage(), 'DETAIL names the key: it is not sent');
        self::assertStringNotContainsString('ERROR', $error->getMessage());
        self::assertFalse($error->isRetryable());

        $error = $this->failure(fn() => $this->db->value('SELECT ?::int', ['hunter2']));
        self::assertSame('22P02', $error->sqlState());
        self::assertStringContainsString('invalid input syntax for type integer: "…"', $error->getMessage());
        self::assertStringNotContainsString('hunter2', $error->getMessage(), 'a data error masks the input');

        $error = $this->failure(fn() => $this->db->query('SELEC 1'));
        self::assertSame('42601', $error->sqlState());
        self::assertStringContainsString('syntax error', $error->getMessage());

        $error = $this->failure(fn() => $this->db->query('SELECT * FROM nowhere'));
        self::assertSame('42P01', $error->sqlState());
        self::assertStringContainsString('"nowhere" does not exist', $error->getMessage(), 'names outside class 22 stay');

        self::assertSame(1, $this->db->value('SELECT 1'), 'the worker goes on after errors');
    }

    public function testParametersAndPoolsAreChecked(): void
    {
        $this->start(pool: 1, broken: true);
        $thrown = $this->thrown(fn(): mixed => (new \ReflectionMethod(Database::class, 'query'))->invoke($this->db, 'SELECT ?', [[1]])); // past the declared types
        self::assertInstanceOf(InvalidArgumentException::class, $thrown, 'an array is not a parameter');
        self::assertStringContainsString('not array', $thrown->getMessage());
        $thrown = $this->thrown(fn(): mixed => $this->db->query('  '));
        self::assertInstanceOf(InvalidArgumentException::class, $thrown, 'no SQL');
        self::assertStringContainsString('needs SQL', $thrown->getMessage());
        $error = $this->failure(fn() => $this->supervisor->call('db', 'db.query', ['sql' => ''], 5.0), rpc: true);
        self::assertStringContainsString('non-empty SQL string', $error->getMessage());
        $error = $this->failure(fn() => $this->supervisor->call('db', 'db.begin', [], 5.0), rpc: true);
        self::assertStringContainsString('needs a transaction id', $error->getMessage());

        $this->supervisor->awaitReady('broken', new TimeoutCancellation(15.0));
        $error = $this->failure(fn() => (new Database($this->supervisor, 'broken'))->query('SELECT 1'));
        self::assertSame(DatabaseException::NO_SQLSTATE, $error->sqlState(), 'only the database workers\' own errors carry a SQLSTATE');
        self::assertSame('the database workers "broken" could not answer: not a database error', $error->getMessage());

        $this->supervisor->stop(0.5);
        $error = $this->failure(fn() => $this->db->value('SELECT 1'));
        self::assertSame(DatabaseException::NO_SQLSTATE, $error->sqlState());
        self::assertStringContainsString('the database workers "db" could not answer', $error->getMessage());
        $error = $this->failure(fn() => $this->db->transaction(static fn() => null));
        self::assertStringContainsString('"db" could not answer', $error->getMessage());
    }

    public function testALostConnectionIsOpenedAgain(): void
    {
        $this->start(pool: 1);
        $first = $this->db->value('SELECT pg_backend_pid()');
        self::server()->dropConnections();

        $second = $this->db->value('SELECT pg_backend_pid()');
        self::assertIsInt($second, 'the call ran again on a new connection, and the caller saw no error');
        self::assertNotSame($first, $second);

        $error = $this->failure(fn() => $this->db->transaction(static function (Transaction $tx): void {
            $tx->value('SELECT 1');
            self::server()->dropConnections();
            $tx->value('SELECT 2');
        }));
        self::assertSame('08006', $error->sqlState(), 'inside a transaction the loss is reported');
        self::assertStringContainsString('the transaction with it', $error->getMessage());

        self::assertSame('again', $this->db->transaction(static fn(Transaction $tx): mixed => $tx->value("SELECT 'again'")), 'and the next one works');
    }

    public function testRetryableStates(): void
    {
        self::assertTrue((new DatabaseException('serialization', '40001'))->isRetryable());
        self::assertTrue((new DatabaseException('deadlock', '40P01'))->isRetryable());
        self::assertFalse((new DatabaseException('other', '40002'))->isRetryable());
        self::assertSame(DatabaseException::NO_SQLSTATE, (new DatabaseException('no state'))->sqlState());
    }

    private function start(int $pool, bool $broken = false): void
    {
        if ($broken) {
            $this->supervisor->register(new WorkerDefinition('broken', (new SelfCommand())->resolve(WorkerFixture::script('db-worker.php')), extraArguments: ['--broken']));
        }
        $this->supervisor->register(new WorkerDefinition(
            'db',
            (new SelfCommand())->resolve(WorkerFixture::script('db-worker.php')),
            pool: $pool,
            restart: new RestartPolicy(0.02, 0.2, 5, 60.0),
            extraArguments: ['--dsn=' . self::server()->dsn()],
        ));
        $this->supervisor->start();
        $this->supervisor->awaitReady('db', new TimeoutCancellation(15.0));
    }

    private static function server(): PostgresServer
    {
        self::assertNotNull(self::$server);

        return self::$server;
    }

    /** @param Closure(): mixed $call */
    private function thrown(Closure $call): Throwable
    {
        try {
            $call();
        } catch (Throwable $e) {
            return $e;
        }
        self::fail('the call was expected to fail');
    }

    /**
     * @param Closure(): mixed $call
     *
     * @return ($rpc is true ? Throwable : DatabaseException)
     */
    private function failure(Closure $call, bool $rpc = false): Throwable
    {
        $thrown = $this->thrown($call);
        if ($rpc || $thrown instanceof DatabaseException) {
            return $thrown;
        }

        throw $thrown;
    }
}
