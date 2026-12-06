<?php

declare(strict_types=1);

namespace Raphp\Tests\Database;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Raphp\Core\App;
use Raphp\Core\App\AppException;
use Raphp\Core\App\Launcher;
use Raphp\Core\App\NewProject;
use Raphp\Core\Config\InvalidConfigException;
use Raphp\Database\DatabaseConfig;
use Raphp\Tests\Support\ChildProcess;
use Raphp\Tests\Support\PostgresServer;

/**
 * The done-when of plan P11.8: the template's database has a migration applied and rolled back by `raphp migrate` and
 * `raphp migrate:rollback`, run as `bin/raphp`.
 */
#[Group('slow')]
final class TemplateMigrationsTest extends TestCase
{
    private const string RAPHP = __DIR__ . '/../../../bin/raphp';

    private ?PostgresServer $server = null;

    private string $folder = '';

    protected function tearDown(): void
    {
        $this->server?->stop();
        if ($this->folder !== '' && is_dir($this->folder)) {
            exec('rm -rf ' . escapeshellarg($this->folder));
        }
    }

    public function testTheTemplatesDatabaseIsMigratedAndRolledBack(): void
    {
        $this->server = PostgresServer::start();
        $this->makeApp("postgresql://raphp@/postgres?host={$this->server->folder}");
        self::assertDirectoryExists("{$this->folder}/database/migrations", 'the template has the folder');
        file_put_contents("{$this->folder}/database/migrations/2026_12_06_093000_create_notes.sql", "-- up\nCREATE TABLE notes (id bigserial PRIMARY KEY, title text NOT NULL);\n\n-- down\nDROP TABLE notes;\n");
        file_put_contents("{$this->folder}/database/migrations/2026_12_06_093100_add_done.sql", "-- up\nALTER TABLE notes ADD COLUMN done boolean NOT NULL DEFAULT false;\n\n-- down\nALTER TABLE notes DROP COLUMN done;\n");

        $status = $this->raphp('migrate:status');
        self::assertSame(0, $status[0], $status[2]);
        self::assertMatchesRegularExpression('/\AMIGRATION +BATCH +APPLIED \(UTC\)\n2026_12_06_093000_create_notes +pending\n2026_12_06_093100_add_done +pending\n\z/', $status[1]);

        $migrate = $this->raphp('migrate');
        self::assertSame(0, $migrate[0], $migrate[2]);
        self::assertMatchesRegularExpression('/\Aapplied 2026_12_06_093000_create_notes \(\d+\.\d ms\)\napplied 2026_12_06_093100_add_done \(\d+\.\d ms\)\n\z/', $migrate[1]);
        self::assertSame(['id', 'title', 'done'], $this->columns());
        self::assertSame([0, "nothing to migrate: every migration is applied\n", ''], $this->raphp('migrate'));

        [$code, $json] = $this->raphp('migrate:status', '--json');
        self::assertSame(0, $code);
        $rows = json_decode($json, true);
        self::assertIsArray($rows);
        self::assertSame([1, 1], array_column($rows, 'batch'));

        $rollback = $this->raphp('migrate:rollback', '--steps=1');
        self::assertSame(0, $rollback[0], $rollback[2]);
        self::assertMatchesRegularExpression('/\Arolled back 2026_12_06_093100_add_done \(\d+\.\d ms\)\n\z/', $rollback[1]);
        self::assertSame(['id', 'title'], $this->columns());

        self::assertSame(0, $this->raphp('migrate:rollback')[0]);
        self::assertSame([], $this->columns(), 'the table is gone');
        self::assertSame([0, "nothing to roll back: no migration is applied\n", ''], $this->raphp('migrate:rollback'));

        file_put_contents("{$this->folder}/database/migrations/2026_12_06_093200_broken.sql", "-- up\nCREATE TABLE other (id int);\nSELECT * FROM nowhere;\n");
        [$code, $out, $err] = $this->raphp('migrate');
        self::assertSame(1, $code);
        self::assertSame("applied 2026_12_06_093000_create_notes", explode(' (', $out)[0], 'what came before stays applied, and is told');
        self::assertSame("raphp migrate: 2026_12_06_093200_broken: relation \"nowhere\" does not exist\n", $err);
    }

    public function testMistakes(): void
    {
        $this->folder = sys_get_temp_dir() . '/raphp-migrate-app-' . bin2hex(random_bytes(4));
        (new NewProject())->create('web', $this->folder);

        self::assertSame([1, '', "raphp migrate: the application has no database: call ->withDatabase() in bootstrap/app.php\n"], $this->launch('migrate'));
        self::assertSame([2, '', "usage: raphp migrate\n"], $this->launch('migrate', '--json'));
        self::assertSame([2, '', "usage: raphp migrate:status [--json]\n"], $this->launch('migrate:status', '--json', '--json'));
        self::assertSame([2, '', "usage: raphp migrate:rollback [--steps=N]\n"], $this->launch('migrate:rollback', '--steps=0'));
        self::assertSame([2, '', "usage: raphp migrate:rollback [--steps=N]\n"], $this->launch('migrate:rollback', '--steps=1', '--steps=2'));

        [, $help] = $this->launch('help');
        self::assertStringContainsString("\n  migrate                      apply the migrations not yet applied\n", $help);
        self::assertStringContainsString("\n  migrate:rollback [--steps=N] undo the last batch of migrations, or the last N\n", $help);

        $this->makeApp('postgresql://app@db/app', $this->folder);
        file_put_contents("{$this->folder}/database/migrations/x.sql", "SELECT 1;\n");
        self::assertSame([1, '', 'raphp migrate: ' . realpath($this->folder) . "/database/migrations/x.sql: a migration is a line \"-- up\", the SQL of the change, then a line \"-- down\" and the SQL that undoes it\n"], $this->launch('migrate'), 'a mistake in a file is found before connecting');
    }

    public function testTheFolderIsASetting(): void
    {
        $database = new DatabaseConfig('pgsql:host=x');
        $app = static fn(mixed $setting): App => new App('/srv/app', new App\Settings($setting === false ? [] : ['database' => ['migrations' => $setting]]), database: $database);

        self::assertSame('/srv/app/database/migrations', $app(false)->migrations()->directory, 'the default');
        self::assertSame('/srv/app/db/changes', $app('db/changes')->migrations()->directory);
        self::assertSame('/var/lib/migrations', $app('/var/lib/migrations')->migrations()->directory);
        self::assertSame('C:\migrations', $app('C:\migrations')->migrations()->directory);
        foreach (['', 3] as $wrong) {
            try {
                $app($wrong)->migrations();
                self::fail('not a path');
            } catch (InvalidConfigException $e) {
                self::assertStringContainsString('database.migrations', $e->getMessage());
                self::assertStringContainsString('DB_MIGRATIONS', $e->getMessage());
            }
        }

        $this->expectException(AppException::class);
        (new App('/srv/app', new App\Settings([])))->migrations();
    }

    /** A template application with the database on; `$folder` given: that one, made already. */
    private function makeApp(string $url, ?string $folder = null): void
    {
        if ($folder === null) {
            $this->folder = sys_get_temp_dir() . '/raphp-migrate-app-' . bin2hex(random_bytes(4));
            (new NewProject())->create('web', $this->folder);
        }
        $bootstrap = (string) file_get_contents("{$this->folder}/bootstrap/app.php");
        file_put_contents("{$this->folder}/bootstrap/app.php", str_replace('// ->withDatabase()', '->withDatabase()', $bootstrap));
        $lines = array_filter(explode("\n", (string) file_get_contents("{$this->folder}/.env")), static fn(string $line): bool => !str_starts_with(ltrim($line), 'DATABASE_URL='));
        file_put_contents("{$this->folder}/.env", implode("\n", [...$lines, "DATABASE_URL=\"{$url}\""]) . "\n");
    }

    /** @return array{int, string, string} through `bin/raphp`, as a user runs it */
    private function raphp(string ...$arguments): array
    {
        $result = (new ChildProcess())->run(self::RAPHP, [...array_values($arguments), "--app={$this->folder}"], timeout: 30.0, readyMarker: '');

        return [$result->exitCode ?? -1, $result->stdout, $result->stderr];
    }

    /** @return array{int, string, string} through the launcher, in this process */
    private function launch(string ...$arguments): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $code = (new Launcher($out, $err))->run(['raphp', ...array_values($arguments), "--app={$this->folder}"], $this->folder);
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    /** @return list<string> the columns of `notes`; none when there is no such table */
    private function columns(): array
    {
        $statement = $this->server?->pdo()->query("SELECT column_name FROM information_schema.columns WHERE table_name = 'notes' ORDER BY ordinal_position");
        self::assertNotNull($statement);
        self::assertNotFalse($statement);

        return array_values(array_filter($statement->fetchAll(\PDO::FETCH_COLUMN), is_string(...)));
    }
}
