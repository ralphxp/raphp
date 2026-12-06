<?php

declare(strict_types=1);

namespace Raphp\Tests\Core\App;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Raphp\Core\App\Internal\Inspect;
use Raphp\Core\App\Launcher;

/**
 * `raphp routes` and `raphp config` (plan P11.8): the route table of an application, its group prefixes and names,
 * the health and metrics routes; the settings by dotted name, every secret masked, as a table or JSON.
 */
final class InspectCommandsTest extends TestCase
{
    private const string APP = __DIR__ . '/../../Fixtures/skeleton';

    private string $folder = '';

    protected function tearDown(): void
    {
        if ($this->folder !== '') {
            exec('rm -rf ' . escapeshellarg($this->folder));
        }
    }

    public function testRoutesListsTheTable(): void
    {
        [$code, $out, $err] = $this->launch(['routes', '--app=' . self::APP]);

        self::assertSame(0, $code, $err);
        self::assertSame(<<<'TEXT'
            METHOD  PATH           NAME
            GET     /              home
            POST    /echo
            GET     /greet/{name}  greet.one

            TEXT, $out);
    }

    public function testRoutesAsJson(): void
    {
        [$code, $out] = $this->launch(['routes', '--json', '--app=' . self::APP]);

        self::assertSame(0, $code);
        self::assertSame([
            ['method' => 'GET', 'pattern' => '/', 'name' => 'home'],
            ['method' => 'POST', 'pattern' => '/echo', 'name' => null],
            ['method' => 'GET', 'pattern' => '/greet/{name}', 'name' => 'greet.one'],
        ], json_decode($out, true));
    }

    public function testConfigMasksSecrets(): void
    {
        $this->folder = sys_get_temp_dir() . '/raphp-inspect-' . bin2hex(random_bytes(4));
        exec('cp -r ' . escapeshellarg(self::APP) . ' ' . escapeshellarg($this->folder));
        file_put_contents("{$this->folder}/config/services.php", <<<'PHP'
            <?php
            return [
                'mail' => ['host' => 'smtp.example', 'password' => 'hunter2', 'port' => 587],
                'api_key' => 'k-123',
                'signing' => ['secret' => ''],
                'db' => 'postgresql://app:hunter2@db:5432/app?sslmode=require',
                'connection' => 'pgsql:host=db;dbname=app;password=hunter2',
                'hosts' => ['a.example', 'b.example'],
                'extra' => [],
            ];
            PHP);

        [$code, $out, $err] = $this->launch(['config', "--app={$this->folder}"]);

        self::assertSame(0, $code, $err);
        self::assertSame(<<<'TEXT'
            app.name                 "Skeleton fixture"
            app.debug                false
            app.listen               "127.0.0.1:0"
            services.mail.host       "smtp.example"
            services.mail.password   "********"
            services.mail.port       587
            services.api_key         "********"
            services.signing.secret  ""
            services.db              "postgresql://app:********@db:5432/app?sslmode=require"
            services.connection      "pgsql:host=db;dbname=app;password=********"
            services.hosts           ["a.example","b.example"]
            services.extra           []

            TEXT, $out);
        self::assertStringNotContainsString('hunter2', $out);
        self::assertStringNotContainsString('k-123', $out);

        [, $json] = $this->launch(['config', '--json', "--app={$this->folder}"]);
        self::assertStringNotContainsString('hunter2', $json);
        $settings = json_decode($json, true);
        self::assertIsArray($settings);
        self::assertSame('********', $settings['services.mail.password']);
        self::assertSame(587, $settings['services.mail.port']);
    }

    /** @return iterable<string, array{string, mixed, mixed}> */
    public static function values(): iterable
    {
        yield 'a secret by its name' => ['app.key', 'base64:abc', Inspect::MASK];
        yield 'a token' => ['app.metrics_token', 'abc', Inspect::MASK];
        yield 'a name with no dot' => ['token', 'abc', Inspect::MASK];
        yield 'in any case' => ['x.ClientSecret', 'abc', Inspect::MASK];
        yield 'a number that is a secret' => ['x.pin_password', 1234, Inspect::MASK];
        yield 'not set: shown as not set' => ['app.key', null, null];
        yield 'empty' => ['app.key', '', ''];
        yield 'a flag' => ['x.auth_enabled', true, true];
        yield 'only the last part names it' => ['passwords.length', 12, 12];
        yield 'an ordinary value' => ['app.name', 'Shop', 'Shop'];
        yield 'a URL without a password' => ['x.url', 'https://user@example.test/a', 'https://user@example.test/a'];
        yield 'a URL with one' => ['x.url', 'redis://:s3cret@cache:6379/0', 'redis://:********@cache:6379/0'];
        yield 'an @ later in the URL' => ['x.url', 'https://example.test/a:b@c', 'https://example.test/a:b@c'];
        yield 'a DSN' => ['x.conn', 'host=db user=app password=s3cret', 'host=db user=app password=********'];
        yield 'pass and pwd' => ['x.conn', 'Server=db;Pass=s3cret;PWD=x', 'Server=db;Pass=********;PWD=********'];
        yield 'a DSN password, then more' => ['x.conn', 'password=s3cret host=db', 'password=******** host=db'];
        yield 'a port, and an @ in the path' => ['x.url', 'http://host:8080/a@b', 'http://host:8080/a@b'];
        yield 'URLs anywhere in the value' => ['x.urls', 'primary=postgres://a:p1@h1 replica=postgres://b:p2@h2', 'primary=postgres://a:********@h1 replica=postgres://b:********@h2'];
    }

    public function testConfigTable(): void
    {
        self::assertSame("no settings\n", Inspect::config([], false));
        self::assertSame("café  1\nab    \"x\"\n", Inspect::config(['café' => 1, 'ab' => 'x'], false), 'widths in characters, not bytes');
        self::assertSame("{}\n", Inspect::config([], true));
    }

    public function testScheduleTable(): void
    {
        self::assertSame("no scheduled tasks\n", Inspect::schedule([], false));
        self::assertSame("[]\n", Inspect::schedule([], true));
        self::assertSame("TASK   WHEN       TIME ZONE  NEXT\nprune  0 * * * *  UTC        2026-12-06 11:00 +00:00\n", Inspect::schedule([['name' => 'prune', 'cron' => '0 * * * *', 'timezone' => 'UTC', 'next' => '2026-12-06 11:00 +00:00']], false));
    }

    public function testMigrationsTable(): void
    {
        self::assertSame("no migrations\n", Inspect::migrations([], false));
        self::assertSame(<<<'TEXT'
            MIGRATION  BATCH  APPLIED (UTC)
            a_notes    1      2026-12-06 09:30:00
            b_gone     2      2026-12-06 09:31:00, its file is gone
            c_new             pending

            TEXT, Inspect::migrations([
            ['name' => 'a_notes', 'batch' => 1, 'appliedAt' => '2026-12-06 09:30:00', 'file' => true],
            ['name' => 'b_gone', 'batch' => 2, 'appliedAt' => '2026-12-06 09:31:00', 'file' => false],
            ['name' => 'c_new', 'batch' => null, 'appliedAt' => null, 'file' => true],
        ], false));
        self::assertSame("[]\n", Inspect::migrations([], true));
    }

    #[DataProvider('values')]
    public function testMasking(string $name, mixed $value, mixed $shown): void
    {
        self::assertSame($shown, Inspect::masked($name, $value));
    }

    public function testMistakes(): void
    {
        [$code, , $err] = $this->launch(['routes', '--yaml', '--app=' . self::APP]);
        self::assertSame([Launcher::EXIT_USAGE, "usage: raphp routes [--json]\n"], [$code, $err]);
        [$code, , $err] = $this->launch(['config', 'app', '--app=' . self::APP]);
        self::assertSame([Launcher::EXIT_USAGE, "usage: raphp config [--json]\n"], [$code, $err]);

        $this->folder = sys_get_temp_dir() . '/raphp-inspect-' . bin2hex(random_bytes(4));
        exec('cp -r ' . escapeshellarg(self::APP) . ' ' . escapeshellarg($this->folder));
        file_put_contents("{$this->folder}/routes/web.php", "<?php return static function (Raphp\\Http\\Routes \$routes): void { \$routes->get('/', static fn() => null); \$routes->get('/', static fn() => null); };\n");
        [$code, , $err] = $this->launch(['routes', "--app={$this->folder}"]);
        self::assertSame([1, "raphp routes: there is already a route GET /\n"], [$code, $err], 'a mistake in the routes is shown as at start');

        [, $help] = $this->launch(['help', '--app=' . self::APP]);
        self::assertStringContainsString("  routes [--json]              the routes the application serves\n", $help);
        self::assertStringContainsString("  config [--json]              the settings, secrets masked\n", $help);
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string, string}
     */
    private function launch(array $arguments): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $code = (new Launcher($out, $err))->run(['raphp', ...$arguments], (string) getcwd());
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }
}
