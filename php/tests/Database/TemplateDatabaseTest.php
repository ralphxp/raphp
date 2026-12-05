<?php

declare(strict_types=1);

namespace Raphp\Tests\Database;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Raphp\Core\App\NewProject;
use Raphp\Tests\Support\ChildProcess;
use Raphp\Tests\Support\PostgresServer;

/**
 * The done-when of plan P11.2: an application made from the template, with `->withDatabase()` turned on and
 * `DATABASE_URL` in its `.env`, reads and writes PostgreSQL through two database workers, run by `bin/raphp`.
 */
#[Group('slow')]
final class TemplateDatabaseTest extends TestCase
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

    public function testTheTemplatesApplicationUsesPostgresThroughTwoWorkers(): void
    {
        $this->server = PostgresServer::start();
        $this->folder = sys_get_temp_dir() . '/raphp-db-app-' . bin2hex(random_bytes(4));
        (new NewProject())->create('web', $this->folder);

        $bootstrap = (string) file_get_contents("{$this->folder}/bootstrap/app.php");
        self::assertStringContainsString('// ->withDatabase()', $bootstrap, 'the template shows how to turn the database on');
        $bootstrap = str_replace('// ->withDatabase()', '->withDatabase()', $bootstrap);
        $bootstrap = str_replace('    ->create();', "    ->withCommand('db-check', 'use the database through the routes', \\App\\DbCheck::run(...))\n    ->create();", $bootstrap);
        file_put_contents("{$this->folder}/bootstrap/app.php", $bootstrap);
        $this->setDatabaseUrl("postgresql://raphp@/postgres?host={$this->server->folder}");
        copy(__DIR__ . '/../Fixtures/db-app/routes.php', "{$this->folder}/routes/web.php");
        copy(__DIR__ . '/../Fixtures/db-app/DbCheck.php', "{$this->folder}/app/DbCheck.php");

        $result = (new ChildProcess())->run(self::RAPHP, ['db-check', "--app={$this->folder}"], timeout: 30.0, readyMarker: '');
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        $report = json_decode(trim($result->stdout), true);
        self::assertIsArray($report, $result->stdout);

        self::assertSame(2, $report['workers'], 'two database workers, from config/database.php');
        self::assertSame([201, 201], $report['created'], 'written through the routes');
        self::assertSame([['id' => 1, 'title' => 'one'], ['id' => 2, 'title' => 'two']], $report['notes'], 'and read back');
        self::assertSame(400, $report['duplicate'], 'a SQL error is the route\'s to answer');
        self::assertIsString($report['duplicateMessage']);
        self::assertStringContainsString('duplicate key value', $report['duplicateMessage']);
        self::assertStringNotContainsString('(title)=(one)', $report['duplicateMessage'], 'without the value');
        self::assertSame('23505', $report['duplicateState']);
        self::assertSame([200, '1'], $report['slow']);
        self::assertLessThan(0.5, $report['quickWhileSlow'], 'a request during a 1 s query is answered at once');
        self::assertStringNotContainsString('ERROR', $result->stderr);
    }

    public function testAMissingDatabaseUrlStopsTheStartWithAReason(): void
    {
        $this->folder = sys_get_temp_dir() . '/raphp-db-app-' . bin2hex(random_bytes(4));
        (new NewProject())->create('web', $this->folder);
        $bootstrap = str_replace('// ->withDatabase()', '->withDatabase()', (string) file_get_contents("{$this->folder}/bootstrap/app.php"));
        file_put_contents("{$this->folder}/bootstrap/app.php", $bootstrap);
        $this->setDatabaseUrl(null); // whatever the template's .env.example gives

        $result = (new ChildProcess())->run(self::RAPHP, ['serve', "--app={$this->folder}", '--listen=127.0.0.1:0'], timeout: 30.0, readyMarker: '');
        self::assertNotSame(0, $result->exitCode);
        self::assertStringContainsString('Invalid configuration (database.url)', $result->stderr);
        self::assertStringContainsString('set DATABASE_URL', $result->stderr);
    }

    /** Sets DATABASE_URL in the application's `.env` (null: removes it), whatever the template put there. */
    private function setDatabaseUrl(?string $url): void
    {
        $lines = array_filter(explode("\n", (string) file_get_contents("{$this->folder}/.env")), static fn(string $line): bool => !str_starts_with(ltrim($line), 'DATABASE_URL='));
        if ($url !== null) {
            $lines[] = "DATABASE_URL=\"{$url}\"";
        }
        file_put_contents("{$this->folder}/.env", implode("\n", $lines) . "\n");
    }
}
