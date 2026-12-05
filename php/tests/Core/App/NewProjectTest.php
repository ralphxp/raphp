<?php

declare(strict_types=1);

namespace Raphp\Tests\Core\App;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Raphp\Core\App;
use Raphp\Core\App\AppException;
use Raphp\Core\App\Launcher;
use Raphp\Core\App\NewProject;
use Raphp\Core\Kernel;
use Raphp\Http\Client\Request;
use Raphp\Http\HttpClient;

/**
 * `raphp new` (P11.1, D101): a new application from `project/web`, which then serves its routes with nothing but the
 * launcher; the kinds without a template yet, and the mistakes it refuses.
 */
final class NewProjectTest extends TestCase
{
    private string $folder = '';

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/raphp-new-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->folder)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->folder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                \assert($file instanceof \SplFileInfo);
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->folder);
        }
    }

    public function testANewWebApplicationServesItsRoutes(): void
    {
        [$code, $out, $err] = $this->launch(['new', basename($this->folder), '--web'], \dirname($this->folder));
        self::assertSame(0, $code, $err);
        self::assertSame("made {$this->folder} (web)\n\n  cd {$this->folder}\n  composer install\n  vendor/bin/raphp serve\n", $out);
        foreach (['bootstrap/app.php', 'routes/web.php', 'config/app.php', 'app/Http/Controllers/HomeController.php', 'composer.json', '.env.example', '.gitignore', 'build.json'] as $file) {
            self::assertFileExists("{$this->folder}/{$file}");
        }
        self::assertFileEquals("{$this->folder}/.env.example", "{$this->folder}/.env", '.env is made from the example');
        $manifest = json_decode((string) file_get_contents("{$this->folder}/composer.json"), true);
        self::assertIsArray($manifest);
        self::assertSame(['php' => '>=8.5', 'raphp/framework' => '^0.2'], $manifest['require'] ?? null, 'the project requires the framework');
        self::assertStringNotContainsString('vendor/autoload', implode('', array_map('file_get_contents', self::files("{$this->folder}/{bootstrap,routes,config}/*.php"))), 'no file of the application requires the autoloader');

        $app = (new Launcher())->load($this->folder);
        self::assertInstanceOf(App::class, $app);
        $seen = [];
        $code = $app->serve('127.0.0.1:0', static function (string $address, Kernel $kernel) use (&$seen): void {
            $client = new HttpClient();
            foreach (['/', '/hello/ada'] as $path) {
                $response = $client->request(new Request("http://{$address}{$path}"));
                $seen[$path] = [$response->getStatus(), $response->getBody()->buffer()];
            }
            $kernel->stop(0);
        }, new NullLogger());

        self::assertSame(0, $code);
        self::assertSame(200, $seen['/'][0] ?? null);
        self::assertStringContainsString('<h1>Raphp</h1>', $seen['/'][1], 'the name from .env, through a controller the container made');
        self::assertSame([200, "Hello, ada!\n"], $seen['/hello/ada'] ?? null);
    }

    public function testKindsWithoutATemplateAndMistakesAreRefused(): void
    {
        [$code, , $err] = $this->launch(['new', $this->folder, '--gui']);
        self::assertSame([1, "raphp new: not available yet: the gui template waits for the GUI work, which is halted\n"], [$code, $err]);
        [$code, , $err] = $this->launch(['new', $this->folder, '--mobile']);
        self::assertSame([1, "raphp new: not available yet: the mobile template (cross-platform) is not started\n"], [$code, $err]);
        self::assertDirectoryDoesNotExist($this->folder);

        foreach ([[], ['--web'], ['one', 'two'], ['one', '--desktop']] as $arguments) {
            [$code, , $err] = $this->launch(['new', ...$arguments]);
            self::assertSame([Launcher::EXIT_USAGE, "usage: raphp new NAME [--web|--gui|--mobile]\n"], [$code, $err], implode(' ', $arguments));
        }

        mkdir($this->folder);
        touch("{$this->folder}/kept");
        [$code, , $err] = $this->launch(['new', $this->folder]);
        $real = (string) realpath($this->folder); // as the launcher sees it: /private/var on macOS, long names on Windows
        self::assertSame([1, "raphp new: {$real} exists and is not an empty folder\n"], [$code, $err]);
        self::assertSame(['kept'], array_values(array_diff((array) scandir($this->folder), ['.', '..'])));

        try {
            (new NewProject())->create('desktop', $this->folder);
            self::fail('a kind that does not exist');
        } catch (AppException $e) {
            self::assertSame('there is no desktop project: the kinds are web, gui, mobile', $e->getMessage());
        }
    }

    public function testAnEmptyFolderIsFilledAndTheTemplatesLeftoversAreNot(): void
    {
        $templates = sys_get_temp_dir() . '/raphp-templates-' . bin2hex(random_bytes(4));
        mkdir("{$templates}/web/vendor/x", 0o777, true);
        file_put_contents("{$templates}/web/vendor/x/f.php", '');
        file_put_contents("{$templates}/web/composer.lock", '{}');
        file_put_contents("{$templates}/web/.env", 'SECRET=1');
        file_put_contents("{$templates}/web/keep.txt", 'kept');
        mkdir($this->folder);
        try {
            (new NewProject($templates))->create('web', $this->folder);
            self::assertSame(['keep.txt'], array_values(array_diff((array) scandir($this->folder), ['.', '..'])), 'vendor/, composer.lock and the template\'s .env stay behind');
        } finally {
            unlink("{$templates}/web/vendor/x/f.php");
            rmdir("{$templates}/web/vendor/x");
            rmdir("{$templates}/web/vendor");
            array_map('unlink', ["{$templates}/web/composer.lock", "{$templates}/web/.env", "{$templates}/web/keep.txt"]);
            rmdir("{$templates}/web");
            rmdir($templates);
        }
    }

    /** @return list<string> */
    private static function files(string $pattern): array
    {
        $files = glob($pattern, GLOB_BRACE);

        return $files === false ? [] : $files;
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string, string}
     */
    private function launch(array $arguments, ?string $cwd = null): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $code = (new Launcher($out, $err))->run(['raphp', ...$arguments], $cwd ?? sys_get_temp_dir());
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }
}
