<?php

declare(strict_types=1);

namespace Raphp\Tests\Core\App;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Raphp\Core\App;
use Raphp\Core\App\Launcher;
use Raphp\Core\App\NewProject;
use Raphp\Core\Config\InvalidConfigException;
use Raphp\Core\Kernel;
use Raphp\Http\Client\Request;
use Raphp\Http\HttpClient;
use Raphp\View\ViewException;

/**
 * The views of an application (plan P11.5): the template's home page is a view, read from the folder `app.views`
 * names (APP_VIEWS), compiled when the application starts, so a view that does not compile, or a folder that is not
 * there, stops the start before anything listens.
 */
final class AppViewsTest extends TestCase
{
    private string $folder = '';

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/raphp-views-' . bin2hex(random_bytes(4));
        (new NewProject())->create('web', $this->folder);
    }

    protected function tearDown(): void
    {
        putenv('APP_VIEWS');
        exec('rm -rf ' . escapeshellarg($this->folder));
    }

    public function testTheHomePageIsAView(): void
    {
        file_put_contents("{$this->folder}/resources/views/home.php", str_replace('<h1>', '<h1 class="edited">', (string) file_get_contents("{$this->folder}/resources/views/home.php")));

        $page = $this->home();

        self::assertStringContainsString('<title>Raphp</title>', $page, 'through the layout');
        self::assertStringContainsString('<h1 class="edited">Raphp</h1>', $page, 'the view in resources/views/home.php');
    }

    public function testTheFolderIsASettingRelativeToTheApplication(): void
    {
        rename("{$this->folder}/resources/views", "{$this->folder}/pages");
        file_put_contents("{$this->folder}/pages/home.php", str_replace('<h1>', '<h1 class="moved">', (string) file_get_contents("{$this->folder}/pages/home.php")));
        putenv('APP_VIEWS=pages');

        self::assertStringContainsString('<h1 class="moved">Raphp</h1>', $this->home());
    }

    public function testTheFolderMayBeAbsolute(): void
    {
        rename("{$this->folder}/resources/views", "{$this->folder}/pages");
        file_put_contents("{$this->folder}/pages/home.php", str_replace('<h1>', '<h1 class="absolute">', (string) file_get_contents("{$this->folder}/pages/home.php")));
        putenv("APP_VIEWS={$this->folder}/pages");

        self::assertStringContainsString('<h1 class="absolute">Raphp</h1>', $this->home());
    }

    public function testAFolderThatIsNotThereStopsTheStart(): void
    {
        putenv('APP_VIEWS=nowhere');

        self::assertSame($this->real('nowhere') . ' is not a folder of views', self::slashes($this->failedStart(ViewException::class)));
    }

    public function testAWindowsPathIsAbsoluteToo(): void
    {
        putenv('APP_VIEWS=Q:\\no\\views');

        self::assertSame('Q:\\no\\views is not a folder of views', $this->failedStart(ViewException::class), 'not joined to the application\'s folder');
    }

    public function testAnEmptySettingStopsTheStart(): void
    {
        putenv('APP_VIEWS=');

        self::assertStringContainsString('app.views', $this->failedStart(InvalidConfigException::class));
    }

    public function testAViewThatDoesNotCompileStopsTheStart(): void
    {
        file_put_contents("{$this->folder}/resources/views/broken.php", "<p>one</p>\n<?php if (: ?>\n");

        self::assertStringStartsWith($this->real('resources/views/broken.php') . ':2: syntax error', self::slashes($this->failedStart(ViewException::class)));
    }

    public function testAnApplicationWithoutViewsStarts(): void
    {
        exec('rm -rf ' . escapeshellarg("{$this->folder}/resources/views"));
        $config = (string) file_get_contents("{$this->folder}/config/app.php");
        file_put_contents("{$this->folder}/config/app.php", preg_replace("/^.*'views' => .*\n/m", '', $config));
        $routes = (string) file_get_contents("{$this->folder}/routes/web.php");
        file_put_contents("{$this->folder}/routes/web.php", str_replace("[HomeController::class, 'index']", "static fn(): Response => new Response(body: 'no views')", $routes));

        self::assertSame('no views', $this->home());
    }

    /** The path in the application's folder as the application sees it (macOS's /private/var, Windows' long names), with / */
    private function real(string $path): string
    {
        return self::slashes((string) realpath($this->folder) . '/' . $path);
    }

    private static function slashes(string $path): string
    {
        return str_replace('\\', '/', $path);
    }

    private function home(): string
    {
        $app = (new Launcher())->load($this->folder);
        self::assertInstanceOf(App::class, $app);
        $body = '';
        $code = $app->serve('127.0.0.1:0', static function (string $address, Kernel $kernel) use (&$body): void {
            $body = (new HttpClient())->request(new Request('http://' . $address . '/'))->getBody()->buffer();
            $kernel->stop(0);
        }, new NullLogger());
        self::assertSame(0, $code);

        return $body;
    }

    /** @param class-string<\Throwable> $class */
    private function failedStart(string $class): string
    {
        $app = (new Launcher())->load($this->folder);
        self::assertInstanceOf(App::class, $app);
        $listened = false;
        try {
            $app->serve('127.0.0.1:0', static function (string $address, Kernel $kernel) use (&$listened): void {
                $listened = true;
                $kernel->stop(0);
            }, new NullLogger());
        } catch (\Throwable $error) {
            self::assertInstanceOf($class, $error);
            self::assertFalse($listened, 'nothing listened');

            return $error->getMessage();
        }
        self::fail('the application started');
    }
}
