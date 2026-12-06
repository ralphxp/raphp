<?php

declare(strict_types=1);

namespace Raphp\Tests\Database;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Raphp\Database\DatabaseConfig;
use Raphp\Database\DatabaseException;
use Raphp\Database\MigrationException;
use Raphp\Database\Migrations;
use Raphp\Tests\Support\PostgresServer;

/** Migrations (plan P11.8): applied in order and recorded, rolled back by batch or by steps, each in a transaction. */
#[Group('slow')]
final class MigrationsTest extends TestCase
{
    private static ?PostgresServer $server = null;

    private string $folder = '';

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/raphp-migrations-' . bin2hex(random_bytes(4));
        mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        if (self::$server !== null) {
            $pdo = self::$server->pdo();
            foreach (['raphp_migrations', 'notes', 'tags', 'broken'] as $table) {
                $pdo->exec("DROP TABLE IF EXISTS {$table} CASCADE");
            }
        }
        exec('rm -rf ' . escapeshellarg($this->folder));
    }

    public function testMigrateAppliesInTheOrderOfTheNamesAsOneBatch(): void
    {
        $this->write('2026_01_02_tags', "-- up\nCREATE TABLE tags (note bigint REFERENCES notes, tag text);\n-- down\nDROP TABLE tags;");
        $this->write('2026_01_01_notes', "-- up\nCREATE TABLE notes (id bigserial PRIMARY KEY, title text NOT NULL);\nINSERT INTO notes (title) VALUES ('first');\n\n-- down\nDROP TABLE notes;");
        $told = [];

        $applied = $this->migrations()->migrate(static function (string $name, float $seconds) use (&$told): void {
            $told[] = $name;
            self::assertGreaterThan(0.0, $seconds);
        });

        self::assertSame(['2026_01_01_notes', '2026_01_02_tags'], $applied, 'notes first: tags refers to it');
        self::assertSame($applied, $told);
        self::assertSame('first', $this->value('SELECT title FROM notes'), 'several statements in a file');
        self::assertSame([['name' => '2026_01_01_notes', 'batch' => 1], ['name' => '2026_01_02_tags', 'batch' => 1]], $this->recorded());
        self::assertSame([], $this->migrations()->migrate(), 'nothing left to apply');

        $this->write('2026_01_03_more', "-- up\nALTER TABLE notes ADD COLUMN done boolean NOT NULL DEFAULT false;\n-- down\nALTER TABLE notes DROP COLUMN done;");
        self::assertSame(['2026_01_03_more'], $this->migrations()->migrate());
        self::assertSame(2, $this->recorded()[2]['batch'], 'a later run is the next batch');
    }

    public function testRollbackUndoesTheLastBatchNewestFirst(): void
    {
        $this->write('a_notes', "-- up\nCREATE TABLE notes (id bigserial PRIMARY KEY);\n-- down\nDROP TABLE notes;");
        $this->migrations()->migrate();
        $this->write('b_tags', "-- up\nCREATE TABLE tags (note bigint REFERENCES notes);\n-- down\nDROP TABLE tags;");
        $this->write('c_broken', "-- up\nCREATE TABLE broken (id int);\n-- down\nDROP TABLE broken;");
        $this->migrations()->migrate();
        $told = [];

        $undone = $this->migrations()->rollback(undone: static function (string $name) use (&$told): void {
            $told[] = $name;
        });

        self::assertSame(['c_broken', 'b_tags'], $undone, 'the second batch, newest first');
        self::assertSame($undone, $told);
        self::assertSame([['name' => 'a_notes', 'batch' => 1]], $this->recorded());
        self::assertFalse($this->exists('tags'));
        self::assertTrue($this->exists('notes'));

        self::assertSame(['a_notes'], $this->migrations()->rollback());
        self::assertSame([], $this->migrations()->rollback(), 'nothing applied: nothing to undo');
        self::assertFalse($this->exists('notes'));
    }

    public function testRollbackBySteps(): void
    {
        $this->write('a_notes', "-- up\nCREATE TABLE notes (id bigserial PRIMARY KEY);\n-- down\nDROP TABLE notes;");
        $this->migrations()->migrate();
        $this->write('b_tags', "-- up\nCREATE TABLE tags (id int);\n-- down\nDROP TABLE tags;");
        $this->write('c_broken', "-- up\nCREATE TABLE broken (id int);\n-- down\nDROP TABLE broken;");
        $this->migrations()->migrate();

        self::assertSame(['c_broken'], $this->migrations()->rollback(1));
        self::assertSame(['b_tags', 'a_notes'], $this->migrations()->rollback(5), 'across batches, as many as there are');
        self::assertSame([], $this->recorded());

        $this->expectException(MigrationException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote('1 or more', '/') . '/');
        $this->migrations()->rollback(0);
    }

    public function testNamesOfDigits(): void
    {
        $this->write('10', "-- up\nCREATE TABLE tags (id int);\n-- down\nDROP TABLE tags;");
        $this->write('9', "-- up\nCREATE TABLE notes (id int);\n-- down\nDROP TABLE notes;");

        self::assertSame(['10', '9'], $this->migrations()->migrate(), 'names, compared as strings');
        self::assertSame(['10', '9'], array_column($this->migrations()->status(), 'name'));
        self::assertSame(['9', '10'], $this->migrations()->rollback());
    }

    public function testAFailingMigrationIsUndoneAndTheOnesBeforeItStay(): void
    {
        $this->write('a_notes', "-- up\nCREATE TABLE notes (id bigserial PRIMARY KEY);\n-- down\nDROP TABLE notes;");
        $this->write('b_broken', "-- up\nCREATE TABLE broken (id int);\nINSERT INTO nowhere VALUES (1);\n-- down\nDROP TABLE broken;");
        $this->write('c_tags', "-- up\nCREATE TABLE tags (id int);\n-- down\nDROP TABLE tags;");

        $migrations = $this->migrations(); // kept: its connection stays open
        try {
            $migrations->migrate();
            self::fail('the migration fails');
        } catch (DatabaseException $e) {
            self::assertSame('b_broken: relation "nowhere" does not exist', $e->getMessage());
            self::assertSame('42P01', $e->sqlState());
        }

        self::assertSame([['name' => 'a_notes', 'batch' => 1]], $this->recorded());
        self::assertTrue($this->exists('notes'));
        self::assertFalse($this->exists('broken'), 'the failing migration is undone whole');
        self::assertFalse($this->exists('tags'), 'and the ones after it are not run');
        self::assertSame(0, $this->value("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory'"), 'the lock is let go, the connection still open');
        self::assertCount(3, $migrations->status(), 'and the connection is usable: its transaction was rolled back');
        self::assertSame(0, $this->value("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory'"));
    }

    public function testRollbackChecksEveryMigrationBeforeUndoingAny(): void
    {
        $this->write('a_notes', "-- up\nCREATE TABLE notes (id bigserial PRIMARY KEY);\n-- down\nDROP TABLE notes;");
        $this->write('b_tags', "-- up\nCREATE TABLE tags (id int);\n");
        $this->migrations()->migrate();

        try {
            $this->migrations()->rollback();
            self::fail('b_tags cannot be undone');
        } catch (MigrationException $e) {
            self::assertSame('b_tags has no "-- down" part, so it cannot be undone: nothing was rolled back', $e->getMessage());
        }
        unlink("{$this->folder}/b_tags.sql");
        try {
            $this->migrations()->rollback();
            self::fail('b_tags has no file');
        } catch (MigrationException $e) {
            self::assertSame("b_tags is applied, but its file is not in {$this->folder}: nothing was rolled back", $e->getMessage());
        }
        self::assertCount(2, $this->recorded());
        self::assertTrue($this->exists('notes'));
    }

    public function testStatus(): void
    {
        self::assertSame([], $this->migrations()->status(), 'no table yet: none applied');
        self::assertFalse($this->exists('raphp_migrations'), 'and the status makes none');

        $this->write('a_notes', "-- up\nCREATE TABLE notes (id bigserial PRIMARY KEY);\n-- down\nDROP TABLE notes;");
        $this->write('b_tags', "-- up\nCREATE TABLE tags (id int);\n-- down\nDROP TABLE tags;");
        $this->migrations()->migrate();
        unlink("{$this->folder}/b_tags.sql");
        $this->write('c_later', "-- up\nSELECT 1;\n");
        file_put_contents("{$this->folder}/README.md", 'not a migration');

        $status = $this->migrations()->status();

        self::assertSame(['a_notes', 'b_tags', 'c_later'], array_column($status, 'name'));
        self::assertSame([1, 1, null], array_column($status, 'batch'));
        self::assertSame([true, false, true], array_column($status, 'file'));
        self::assertNull($status[2]['appliedAt']);
        self::assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\z/', (string) $status[0]['appliedAt']);
        self::assertEqualsWithDelta(time(), strtotime($status[0]['appliedAt'] . ' UTC'), 60, 'in UTC');
    }

    public function testAMissingFolder(): void
    {
        $migrations = new Migrations(static fn() => throw new \LogicException('not connected'), "{$this->folder}/none");

        $this->expectException(MigrationException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote("there is no folder {$this->folder}/none for the migrations", '/') . '/');
        $migrations->migrate();
    }

    public function testAConnectionThatFailsDoesNotShowThePassword(): void
    {
        $migrations = Migrations::of(new DatabaseConfig("pgsql:host={$this->folder};dbname=x", 'app', 'hunter2'), $this->folder);

        try {
            $migrations->status();
            self::fail('there is no server');
        } catch (DatabaseException $e) {
            self::assertStringStartsWith('cannot connect to the database: ', $e->getMessage());
            self::assertStringNotContainsString('hunter2', $e->getMessage());
        }
    }

    /** @return iterable<string, array{string, array{string, ?string}|string}> */
    public static function files(): iterable
    {
        yield 'up and down' => ["-- up\nCREATE TABLE a (id int);\n-- down\nDROP TABLE a;\n", ['CREATE TABLE a (id int);', 'DROP TABLE a;']];
        yield 'no down' => ["-- up\nSELECT 1;\n", ['SELECT 1;', null]];
        yield 'an empty down' => ["-- up\nSELECT 1;\n-- down\n-- nothing to undo\n", ['SELECT 1;', null]];
        yield 'comments first, any case and spaces' => ["-- notes\n/* the table */\n\n  --UP  \r\nSELECT 1;\r\n--  Down\r\nSELECT 2;\r\n", ['SELECT 1;', 'SELECT 2;']];
        yield 'a "-- up" inside a line is SQL' => ["-- up\nSELECT '-- down';\n", ["SELECT '-- down';", null]];
        yield 'a "-- down" after SQL on its line is SQL' => ["-- up\nSELECT 1; -- down\n", ['SELECT 1; -- down', null]];
        yield 'only down' => ["-- down\nDROP TABLE a;\n", 'a migration is a line "-- up"'];
        yield 'no markers' => ["CREATE TABLE a (id int);\n", 'a migration is a line "-- up"'];
        yield 'down first' => ["-- down\nDROP TABLE a;\n-- up\nCREATE TABLE a (id int);\n", 'a migration is a line "-- up"'];
        yield 'two ups' => ["-- up\nSELECT 1;\n-- up\nSELECT 2;\n", 'a migration is a line "-- up"'];
        yield 'three markers' => ["-- up\nSELECT 1;\n-- down\nSELECT 2;\n-- down\nSELECT 3;\n", 'a migration is a line "-- up"'];
        yield 'SQL before up' => ["SELECT 0;\n-- up\nSELECT 1;\n", 'SQL before the "-- up" line'];
        yield 'an empty up' => ["-- up\n-- later\n-- down\nSELECT 1;\n", 'the "-- up" part holds no SQL'];
    }

    /** @param array{string, ?string}|string $expected the parts, or a piece of the error */
    #[DataProvider('files')]
    public function testParse(string $sql, array|string $expected): void
    {
        $file = $this->write('x', $sql);
        if (\is_string($expected)) {
            $this->expectException(MigrationException::class);
            $this->expectExceptionMessageMatches('/' . preg_quote("{$file}: {$expected}", '/') . '/');
        }

        self::assertSame($expected, Migrations::parse($file));
    }

    public function testAFileThatCannotBeRead(): void
    {
        $this->expectException(MigrationException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote("{$this->folder}/none.sql cannot be read", '/') . '/');
        Migrations::parse("{$this->folder}/none.sql");
    }

    public function testFilesAreTheSqlFilesInTheOrderOfTheirNames(): void
    {
        $this->write('10_b', '');
        $this->write('9_a', '');
        $this->write('2026_c', '');
        mkdir("{$this->folder}/folder.sql");
        file_put_contents("{$this->folder}/.sql", '');
        file_put_contents("{$this->folder}/notes.txt", '');

        self::assertSame(['10_b', '2026_c', '9_a'], array_keys((new Migrations(static fn() => throw new \LogicException(), $this->folder))->files()), 'by string, so names start with a fixed-width date');
    }

    private function migrations(): Migrations
    {
        return new Migrations(fn(): \PDO => $this->pdo(), $this->folder);
    }

    private function pdo(): \PDO
    {
        self::$server ??= PostgresServer::start();

        return self::$server->pdo();
    }

    private function write(string $name, string $sql): string
    {
        $file = "{$this->folder}/{$name}.sql";
        file_put_contents($file, $sql);

        return $file;
    }

    /** @return list<array{name: string, batch: int}> */
    private function recorded(): array
    {
        $statement = $this->pdo()->query('SELECT name, batch FROM raphp_migrations ORDER BY name');
        self::assertNotFalse($statement);

        $rows = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            self::assertIsArray($row);
            self::assertIsString($row['name']);
            self::assertIsInt($row['batch']);
            $rows[] = ['name' => $row['name'], 'batch' => $row['batch']];
        }

        return $rows;
    }

    private function exists(string $table): bool
    {
        return $this->value("SELECT (to_regclass('{$table}') IS NOT NULL)::int") === 1;
    }

    private function value(string $sql): mixed
    {
        $statement = $this->pdo()->query($sql);
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }
}
