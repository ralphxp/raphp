<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Theme;

use PHPUnit\Framework\TestCase;

use function Raphp\Async\delay;

use Raphp\Core\Kernel;
use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\MemoryHandler;
use Raphp\Tests\Support\ShimFixture;
use Raphp\Tests\Ui\Fixture\CounterScreen;
use Raphp\Ui\Application;
use Raphp\Ui\Ffi\Shim;
use Raphp\Ui\Theme\ColorScheme;
use Raphp\Ui\Theme\Theme;
use Raphp\Ui\Theme\ThemeMode;
use Raphp\Ui\Window;
use RuntimeException;

/**
 * The application follows the desktop's light or dark setting (plan P4.7), with the real headless shim: the desktop
 * switching (`appearance.simulate`, which reports `appearance.changed` as the window backend does) changes the
 * colors the window is drawn with, and the screens render again.
 */
final class ApplicationThemeTest extends TestCase
{
    private Shim $shim;

    private MemoryHandler $logs;

    protected function setUp(): void
    {
        $this->shim = ShimFixture::library()->start();
        $this->logs = new MemoryHandler();
    }

    protected function tearDown(): void
    {
        if (isset($this->shim)) { // unset when setUp skipped the test (no shim built)
            $this->shim->close();
        }
    }

    public function testBySystemTheWindowFollowsTheDesktopBothWays(): void
    {
        $screen = new CounterScreen();
        $app = $this->application(ThemeMode::System);
        $window = $app->open($screen, new Window(width: 200, height: 100));
        $seen = [];

        $exit = $app->run(function (Application $app) use ($window, $screen, &$seen): void {
            delay(0.05);
            $seen[] = [$app->currentTheme()->get()->scheme, $this->corner($window), $screen->builds];

            $this->desktop('dark');
            $seen[] = [$app->currentTheme()->get()->scheme, $this->corner($window), $screen->builds];

            $this->desktop('no_preference');
            $seen[] = [$app->currentTheme()->get()->scheme, $this->corner($window), $screen->builds];
            $app->quit();
        });

        self::assertSame(0, $exit, $this->logged());
        self::assertSame([
            [ColorScheme::Light, "\xFF\xFF\xFF\xFF", 1],
            [ColorScheme::Dark, "\x1E\x1E\x1E\xFF", 2],
            [ColorScheme::Light, "\xFF\xFF\xFF\xFF", 3],
        ], $seen, 'light, dark when the desktop says so, light again for no preference; each change renders the screen');
    }

    public function testAFixedModeIgnoresTheDesktopAndSetThemeModeSwitchesAtOnce(): void
    {
        $custom = Theme::dark(background: '#102030');
        $app = $this->application(ThemeMode::Light, $custom);
        $window = $app->open(new CounterScreen(), new Window(width: 200, height: 100));
        $seen = [];

        $exit = $app->run(function (Application $app) use ($window, &$seen): void {
            delay(0.05);
            $this->desktop('dark');
            $seen[] = $this->corner($window); // still light: the mode is fixed

            $app->setThemeMode(ThemeMode::Dark);
            delay(0.05);
            $seen[] = $this->corner($window); // the custom dark theme

            $app->setThemeMode(ThemeMode::System);
            delay(0.05);
            $seen[] = $this->corner($window); // the desktop said dark earlier: still dark
            $app->quit();
        });

        self::assertSame(0, $exit, $this->logged());
        self::assertSame(["\xFF\xFF\xFF\xFF", "\x10\x20\x30\xFF", "\x10\x20\x30\xFF"], $seen);
    }

    public function testTheChosenThemeIsSentBeforeAnyOtherCommandSoTheFirstFrameHasIt(): void
    {
        $logger = new Logger('test', [$this->logs]);
        $kernel = new Kernel($logger, 2.0, static function (int $code): never {
            throw new RuntimeException("force exit {$code} must not happen in these tests");
        });
        $app = new Application($kernel, $this->shim, $logger, themeMode: ThemeMode::Light, lightTheme: new Theme(background: '#F0E0D0'));
        $window = $app->open(new CounterScreen(), new Window(width: 200, height: 100));
        $corner = '';

        $exit = $app->run(function (Application $app) use ($window, &$corner): void {
            delay(0.05);
            $corner = $this->corner($window);
            $app->quit();
        });

        self::assertSame(0, $exit, $this->logged());
        self::assertSame("\xF0\xE0\xD0\xFF", $corner, 'no desktop event needed: the custom light theme from the start');
    }

    public function testAFixedDarkModeStaysDarkWhenTheDesktopSaysLight(): void
    {
        $app = $this->application(ThemeMode::Dark);
        $window = $app->open(new CounterScreen(), new Window(width: 200, height: 100));
        $seen = [];

        $exit = $app->run(function (Application $app) use ($window, &$seen): void {
            delay(0.05);
            $seen[] = $this->corner($window);
            $this->desktop('light');
            $seen[] = $this->corner($window);
            $app->quit();
        });

        self::assertSame(0, $exit, $this->logged());
        self::assertSame(["\x1E\x1E\x1E\xFF", "\x1E\x1E\x1E\xFF"], $seen);
    }

    public function testTheSameThemeAgainSendsAndRendersNothing(): void
    {
        $screen = new CounterScreen();
        $app = $this->application(ThemeMode::System);
        $app->open($screen);

        $exit = $app->run(function (Application $app) use ($screen): void {
            delay(0.05);
            $batches = $this->batches();
            $this->desktop('light'); // already light
            $app->setThemeMode(ThemeMode::Light);
            self::assertSame(1, $screen->builds);
            self::assertSame($batches + 1, $this->batches(), 'only the simulate itself');
            $app->quit();
        });

        self::assertSame(0, $exit, $this->logged());
    }

    private function application(ThemeMode $mode, ?Theme $dark = null): Application
    {
        $logger = new Logger('test', [$this->logs]);
        $kernel = new Kernel($logger, 2.0, static function (int $code): never {
            throw new RuntimeException("force exit {$code} must not happen in these tests");
        });

        return new Application($kernel, $this->shim, $logger, themeMode: $mode, darkTheme: $dark);
    }

    /** The desktop switches: the shim reports it as the window backend would, and the application reacts. */
    private function desktop(string $scheme): void
    {
        $this->shim->send([['op' => 'appearance.simulate', 'color_scheme' => $scheme]]);
        delay(0.1);
    }

    /** @phpstan-impure the shim's live count */
    private function batches(): int
    {
        $batches = $this->shim->diagnostics()['batches'] ?? null;

        return is_int($batches) ? $batches : -1;
    }

    /** The top left pixel of the window as drawn now. */
    private function corner(int $window): string
    {
        $this->shim->advance(20);

        return substr($this->shim->frame($window)->pixels, 0, 4);
    }

    private function logged(): string
    {
        return implode(' | ', array_map(static function ($record): string {
            $exception = $record->context['exception'] ?? null;

            return $record->message . ($exception instanceof \Throwable ? ': ' . $exception->getMessage() : '');
        }, $this->logs->getRecords()));
    }
}
