<?php

declare(strict_types=1);

namespace Raphp\Tests\Database;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Raphp\Core\App;
use Raphp\Core\App\AppWorker;
use Raphp\Core\App\Settings;
use Raphp\Core\Config\InvalidConfigException;
use Raphp\Database\DatabaseConfig;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Supervisor\Supervisor;

/** `config/database.php` (plan P11.2c): the URL or DSN, the workers, the timeout; and `withDatabase()`. */
final class DatabaseConfigTest extends TestCase
{
    /** @return iterable<string, array{string, string, ?string, ?string}> */
    public static function urls(): iterable
    {
        yield 'all parts' => ['postgresql://app:s3cret@db.example:6432/notes', 'pgsql:host=db.example;port=6432;dbname=notes', 'app', 's3cret'];
        yield 'postgres scheme, no port' => ['postgres://app@localhost/notes', 'pgsql:host=localhost;dbname=notes', 'app', null];
        yield 'percent-encoded' => ['postgresql://my%40app:p%3Aa%2Fss%40@h/my%20db', 'pgsql:host=h;dbname=my db', 'my@app', 'p:a/ss@'];
        yield 'a socket folder' => ['postgresql://raphp@/postgres?host=/run/postgresql', 'pgsql:host=/run/postgresql;dbname=postgres', 'raphp', null];
        yield 'IPv6 and options' => ['postgresql://u:p@[::1]:5432/d?sslmode=require&application_name=raphp&connect_timeout=5', 'pgsql:host=::1;port=5432;dbname=d;sslmode=require;application_name=raphp;connect_timeout=5', 'u', 'p'];
        yield 'nothing but the host' => ['postgresql://h', 'pgsql:host=h', null, null];
    }

    #[DataProvider('urls')]
    public function testAUrlBecomesADsnAndCredentials(string $url, string $dsn, ?string $user, ?string $password): void
    {
        $config = DatabaseConfig::fromSettings(self::settings(['url' => $url]));
        self::assertSame([$dsn, $user, $password], [$config->dsn, $config->user, $config->password]);
        self::assertSame([2, 30.0], [$config->workers, $config->timeout], 'the defaults');
    }

    public function testADsnIsTakenAsItIsWithItsCredentialsBeside(): void
    {
        $config = DatabaseConfig::fromSettings(self::settings(['url' => ' pgsql:host=h;dbname=d ', 'username' => 'u', 'password' => 'p', 'workers' => '4', 'timeout' => '2.5']));
        self::assertSame(['pgsql:host=h;dbname=d', 'u', 'p', 4, 2.5], [$config->dsn, $config->user, $config->password, $config->workers, $config->timeout]);

        $config = DatabaseConfig::fromSettings(self::settings(['url' => 'sqlite::memory:', 'workers' => 1, 'timeout' => null]), 'database');
        self::assertSame(['sqlite::memory:', null, null, 1, null], [$config->dsn, $config->user, $config->password, $config->workers, $config->timeout]);
        self::assertSame(64, DatabaseConfig::fromSettings(self::settings(['url' => 'pgsql:', 'workers' => 64.0]))->workers);
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function mistakes(): iterable
    {
        yield 'no url' => [[], 'database.url', 'set DATABASE_URL'];
        yield 'empty url' => [['url' => '  '], 'database.url', 'set DATABASE_URL'];
        yield 'not a url' => [['url' => 'mysql://u:hunter2@h/d'], 'database.url', 'not a database URL'];
        yield 'an unknown parameter' => [['url' => 'postgresql://u:hunter2@h/d?options=-c'], 'database.url', 'the URL parameter "options" is not one Raphp passes on'];
        yield 'a list parameter' => [['url' => 'postgresql://u:hunter2@h/d?host[]=x'], 'database.url', 'the URL parameter "host"'];
        yield 'a semicolon' => [['url' => 'postgresql://u:hunter2@h/d%3Bhost=evil'], 'database.url', 'the dbname of the URL holds a ";"'];
        yield 'no workers' => [['url' => 'pgsql:', 'workers' => 0], 'database.workers', 'from 1 to 64'];
        yield 'too many workers' => [['url' => 'pgsql:', 'workers' => 65], 'database.workers', 'from 1 to 64'];
        yield 'half a worker' => [['url' => 'pgsql:', 'workers' => '1.5'], 'database.workers', 'whole number'];
        yield 'words for workers' => [['url' => 'pgsql:', 'workers' => 'two'], 'database.workers', 'whole number'];
        yield 'a zero timeout' => [['url' => 'pgsql:', 'timeout' => 0], 'database.timeout', 'above 0'];
        yield 'a word timeout' => [['url' => 'pgsql:', 'timeout' => 'soon'], 'database.timeout', 'above 0'];
    }

    /** @param array<string, mixed> $database */
    #[DataProvider('mistakes')]
    public function testMistakesAreExplainedWithoutTheUrl(array $database, string $key, string $reason): void
    {
        try {
            DatabaseConfig::fromSettings(self::settings($database));
            self::fail('accepted');
        } catch (InvalidConfigException $e) {
            self::assertStringContainsString("Invalid configuration ({$key})", $e->getMessage());
            self::assertStringContainsString($reason, $e->getMessage());
            self::assertStringNotContainsString('hunter2', $e->getMessage());
        }
    }

    public function testWithDatabaseDeclaresTheWorkersAndTheService(): void
    {
        $folder = sys_get_temp_dir() . '/raphp-dbconfig-' . bin2hex(random_bytes(4));
        mkdir("{$folder}/config", 0o777, true);
        try {
            file_put_contents("{$folder}/config/database.php", "<?php return ['url' => 'pgsql:host=/nowhere', 'workers' => 3];");
            $app = App::configure($folder)->withDatabase('store')->create();
            $workers = (new \ReflectionProperty(App::class, 'workers'))->getValue($app);
            self::assertIsArray($workers);
            self::assertSame(['store'], array_keys($workers));
            self::assertInstanceOf(AppWorker::class, $workers['store']);
            self::assertSame(3, $workers['store']->pool);
            $services = (new \ReflectionProperty(App::class, 'services'))->getValue($app);
            self::assertIsArray($services);
            $factory = $services[\Raphp\Database\Database::class] ?? null;
            self::assertInstanceOf(\Closure::class, $factory);
            $database = $factory(new Supervisor(new ProcessSpawner(new ChannelFactory(), new NullLogger()), new NullLogger()));
            self::assertInstanceOf(\Raphp\Database\Database::class, $database);
            $thrown = null;
            try {
                $database->value('SELECT 1');
            } catch (\Throwable $e) {
                $thrown = $e;
            }
            self::assertInstanceOf(InvalidArgumentException::class, $thrown, 'no such pool in this supervisor');
            self::assertStringContainsString('"store"', $thrown->getMessage(), 'the service calls the pool it was declared with');
            $later = App::configure($folder)->withDatabase()->withCommand('x', 'x', static fn(): int => 0)->withConfig()->create();
            self::assertSame(['db'], array_keys((array) (new \ReflectionProperty(App::class, 'workers'))->getValue($later)), 'later calls keep the database');

            $kept = 'kept';
            $services = (new \ReflectionProperty(App::class, 'services'))->getValue(App::configure($folder)->withServices([\Raphp\Database\Database::class => $kept])->withDatabase()->create());
            self::assertIsArray($services);
            self::assertSame($kept, $services[\Raphp\Database\Database::class], 'the application\'s own definition wins');

            try {
                App::configure($folder)->withWorkers(new AppWorker('db', static function (): void {}))->withDatabase()->create();
                self::fail('two pools named db');
            } catch (InvalidArgumentException $e) {
                self::assertSame('two workers are named db: the database\'s and another', $e->getMessage());
            }
            self::assertSame([], (new \ReflectionProperty(App::class, 'workers'))->getValue(App::configure($folder)->create()), 'no database unless asked');

            unlink("{$folder}/config/database.php");
            $this->expectException(InvalidConfigException::class);
            App::configure($folder)->withDatabase()->create();
        } finally {
            exec('rm -rf ' . escapeshellarg($folder));
        }
    }

    /** @param array<string, mixed> $database */
    private static function settings(array $database): Settings
    {
        return new Settings(['database' => $database]);
    }
}
