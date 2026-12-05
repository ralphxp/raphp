<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui;

use PHPUnit\Framework\TestCase;
use Raphp\Async\DeferredFuture;

use function Raphp\Async\delay;

use Raphp\Core\Kernel;
use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\LogLevel;
use Raphp\Core\Logging\MemoryHandler;
use Raphp\Tests\Support\ShimFixture;
use Raphp\Tests\Ui\Fixture\CounterScreen;
use Raphp\Tests\Ui\Fixture\QueryScreen;
use Raphp\Tests\Ui\Fixture\QueryState;
use Raphp\Tests\Ui\Fixture\WaitingScreen;
use Raphp\Ui\Application;
use Raphp\Ui\Ffi\Shim;
use Raphp\Ui\Ffi\ShimEvent;
use Raphp\Ui\Widget\Button;
use Raphp\Ui\Widget\Label;
use Raphp\Ui\Widget\TextInput;
use Raphp\Ui\Window;
use Revolt\EventLoop;
use RuntimeException;

/**
 * The application kernel (plan P4.5) with the real headless shim and the real kernel, in this process: windows,
 * one render per turn, closing, a screen that fails to build, a UI that fails. The shutdown order with real
 * workers is in {@see ApplicationShutdownTest}.
 */
final class ApplicationTest extends TestCase
{
    private MemoryHandler $logs;

    private Shim $shim;

    protected function setUp(): void
    {
        $this->logs = new MemoryHandler();
        $this->shim = ShimFixture::library()->start();
    }

    protected function tearDown(): void
    {
        if (isset($this->shim)) { // unset when setUp skipped the test (no shim built)
            $this->shim->close();
        }
    }

    public function testAWindowOpensAndAClickThatChangesTheStateThreeTimesRendersOnce(): void
    {
        $screen = new CounterScreen(step: 3);
        $app = $this->application();
        $window = $app->open($screen, new Window(title: 'Counter', width: 300, height: 200));

        $exit = $app->run(function (Application $app) use ($window, $screen): void {
            delay(0.05);
            self::assertSame([$window], $app->windows());
            self::assertSame('Count: 0', $this->labelText($app));
            $batches = $this->batches();

            $app->onShimEvent(self::click($this->find($app, Button::class)));
            $this->until(static fn(): bool => $app->runningHandlers() === 0);
            delay(0.05);

            self::assertSame('Count: 3', $this->labelText($app));
            self::assertSame(2, $screen->builds, 'built when opened, then once for three changes');
            self::assertSame($batches + 1, $this->batches(), 'one batch for the re-render');
            $app->quit(5);
        });

        self::assertSame(5, $exit, 'the code given to quit(): ' . $this->logged());
        $this->assertNoWarnings();
        self::assertTrue($app->isUiGone());
        self::assertTrue($this->shim->isClosed(), 'the shutdown closed the shim');
    }

    public function testRealClicksFromTheShimReachTheHandlers(): void
    {
        $screen = new CounterScreen();
        $app = $this->application();
        $window = $app->open($screen, new Window(width: 200, height: 100));

        $exit = $app->run(function (Application $app) use ($window): void {
            delay(0.05);
            $click = static fn(string $kind): array => ['op' => 'input.simulate', 'window' => $window, 'event' => ['kind' => $kind, 'x' => 10, 'y' => 30]];
            $this->shim->send([$click('pointer.down'), $click('pointer.up')]);
            $this->until(fn(): bool => $this->labelText($app) === 'Count: 1');
            self::assertSame('Count: 1', $this->labelText($app), 'the click went shim, listener, dispatcher, handler, state, render');
            $app->quit(0);
        });

        self::assertSame(0, $exit, $this->logged());
        $this->assertNoWarnings();
    }

    public function testManyChangesInOneTurnScheduleOneRender(): void
    {
        $app = $this->application();
        $window = $app->open(new CounterScreen());

        $exit = $app->run(static function (Application $app) use ($window): void {
            delay(0.05);
            $state = $app->state($window);
            self::assertNotNull($state);
            $before = count(EventLoop::getIdentifiers());
            $state->update(count: 1);
            $state->update(count: 2);
            $state->update(count: 3);
            self::assertCount($before + 1, EventLoop::getIdentifiers(), 'three changes, one scheduled render');
            $app->quit(0);
        });

        self::assertSame(0, $exit, $this->logged());
    }

    public function testTextChangesReachTheStateAfterTheApplicationsDebounce(): void
    {
        $logger = new Logger('test', [$this->logs]);
        $kernel = new Kernel($logger, 2.0, static function (int $code): never {
            throw new RuntimeException("force exit {$code} must not happen in these tests");
        });
        $app = new Application($kernel, $this->shim, $logger, textDebounce: 0.1);
        $window = $app->open(new QueryScreen());

        $exit = $app->run(function (Application $app) use ($window): void {
            delay(0.05);
            $input = $this->find($app, TextInput::class);
            $changed = static fn(string $text, int $revision): ShimEvent => new ShimEvent('text.changed', ['type' => 'text.changed', 'window' => $window, 'widget' => $input, 'text' => $text, 'revision' => $revision]);
            $app->onShimEvent($changed('a', 1));
            $app->onShimEvent($changed('ab', 2));
            delay(0.03);
            $state = $app->state($window)?->get();
            self::assertInstanceOf(QueryState::class, $state);
            self::assertSame('', $state->query, 'not before the debounce');

            delay(0.15);
            $state = $app->state($window)?->get();
            self::assertInstanceOf(QueryState::class, $state);
            self::assertSame('ab', $state->query, 'after it, the latest text');
            $app->quit(0);
        });

        self::assertSame(0, $exit, $this->logged());
    }

    public function testClosingTheLastWindowQuitsWithZero(): void
    {
        $app = $this->application();
        $window = $app->open(new CounterScreen());

        $exit = $app->run(static function (Application $app) use ($window): void {
            delay(0.02);
            $app->onShimEvent(new ShimEvent('window.close_requested', ['type' => 'window.close_requested', 'window' => $window]));
            delay(5); // the quit ends this
        });

        self::assertSame(0, $exit, $this->logged());
        self::assertSame([], $app->windows());
        $this->assertNoWarnings();
    }

    public function testClosingOneOfTwoWindowsKeepsTheApplicationRunning(): void
    {
        $app = $this->application();
        $first = $app->open(new CounterScreen());
        $second = $app->open(new CounterScreen());

        $exit = $app->run(static function (Application $app) use ($first, $second): void {
            delay(0.02);
            $app->onShimEvent(new ShimEvent('window.close_requested', ['type' => 'window.close_requested', 'window' => $first]));
            delay(0.05);
            self::assertSame([$second], $app->windows());
            $app->quit(3);
        });

        self::assertSame(3, $exit, $this->logged());
        $this->assertNoWarnings();
    }

    public function testTheLastWindowClosingNeedNotQuit(): void
    {
        $app = $this->application(quitWhenLastWindowCloses: false);
        $window = $app->open(new CounterScreen());

        $exit = $app->run(function (Application $app) use ($window): void {
            delay(0.02);
            $this->until(fn(): bool => $this->widgetsInShim() === 3);
            self::assertSame(3, $this->widgetsInShim(), 'the window is up');
            $app->close($window);
            $this->until(fn(): bool => $this->widgetsInShim() === 0);
            self::assertSame([], $app->windows());
            self::assertSame(0, $this->widgetsInShim(), 'the shim destroyed the widgets');
            self::assertSame([], $this->shim->diagnostics()['windows'] ?? null, 'and the window');
            $app->quit(4);
        });

        self::assertSame(4, $exit, $this->logged());
    }

    public function testAScreenThatFailsToBuildIsLoggedAndTheWindowKeepsItsLastPicture(): void
    {
        $screen = new CounterScreen();
        $app = $this->application();
        $window = $app->open($screen);

        $exit = $app->run(function (Application $app) use ($window): void {
            delay(0.02);
            $app->state($window)?->update(broken: true);
            delay(0.05);
            self::assertSame('Count: 0', $this->labelText($app), 'the last render stands');
            $app->state($window)?->update(broken: false, count: 7);
            delay(0.05);
            self::assertSame('Count: 7', $this->labelText($app), 'the next good state renders');
            $app->quit(0);
        });

        self::assertSame(0, $exit, 'a failed build does not stop the application: ' . $this->logged());
        self::assertTrue($this->logs->hasErrorThatContains('a screen failed to build; the window keeps what it showed'));
        self::assertFalse($this->logs->hasWarningRecords(), 'the shim refused nothing');
    }

    public function testAFailedShimStopsTheApplicationWithTheErrorCode(): void
    {
        $app = $this->application();
        $app->open(new CounterScreen());

        $exit = $app->run(static function (Application $app): void {
            delay(0.02);
            $app->onShimEvent(new ShimEvent('shim.failed', ['type' => 'shim.failed', 'reason' => 'the UI thread panicked']));
            delay(5);
        });

        self::assertSame(Kernel::EXIT_ERROR, $exit, $this->logged());
        self::assertTrue($app->isUiGone());
        self::assertTrue($this->logs->hasErrorThatContains('the UI has failed; stopping'));
    }

    public function testASendThatFailsAtTheEndOfATurnIsAFailedUiToo(): void
    {
        $app = $this->application();
        $window = $app->open(new CounterScreen());

        $exit = $app->run(function (Application $app) use ($window): void {
            delay(0.02);
            $this->shim->close(); // the shim is gone under the application's feet
            $app->state($window)?->update(count: 1);
            delay(5);
        });

        self::assertSame(Kernel::EXIT_ERROR, $exit, $this->logged());
        self::assertTrue($this->logs->hasErrorThatContains('the UI has failed; stopping'));
    }

    public function testWithContinueWithoutUiTheApplicationCarriesOnWithoutWindows(): void
    {
        $app = $this->application(continueWithoutUi: true);
        $window = $app->open(new CounterScreen());
        $state = null;

        $exit = $app->run(static function (Application $app) use ($window, &$state): void {
            delay(0.02);
            $state = $app->state($window);
            $app->onShimEvent(new ShimEvent('shim.failed', ['type' => 'shim.failed', 'reason' => 'gone']));
            delay(0.05);
            self::assertTrue($app->isUiGone());
            self::assertSame([], $app->windows());
            $state?->update(count: 9); // a state change after the UI is gone renders nothing and fails nothing
            delay(0.05);
            $app->quit(0);
        });

        self::assertSame(0, $exit, $this->logged());
        self::assertTrue($this->logs->hasErrorThatContains('carrying on without it, as configured'));
    }

    public function testAHandlerStillWaitingDoesNotHoldUpTheShutdown(): void
    {
        /** @var DeferredFuture<null> $never a future with no value, whose type nothing else gives */
        $never = new DeferredFuture();
        $app = $this->application();
        $app->open(new WaitingScreen($never));

        $started = hrtime(true);
        $exit = $app->run(function (Application $app): void {
            delay(0.02);
            $app->onShimEvent(self::click($this->find($app, Button::class)));
            delay(0.02);
            self::assertSame(1, $app->runningHandlers());
            $app->quit(0);
        });

        self::assertSame(0, $exit, $this->logged());
        self::assertLessThan(2.0, (hrtime(true) - $started) / 1e9);
        $never->complete();
    }

    private function application(bool $quitWhenLastWindowCloses = true, bool $continueWithoutUi = false): Application
    {
        $logger = new Logger('test', [$this->logs]);
        $kernel = new Kernel($logger, 2.0, static function (int $code): never {
            throw new RuntimeException("force exit {$code} must not happen in these tests");
        });

        return new Application($kernel, $this->shim, $logger, quitWhenLastWindowCloses: $quitWhenLastWindowCloses, continueWithoutUi: $continueWithoutUi);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     */
    private function find(Application $app, string $class): int
    {
        for ($id = 1; $id < 100; ++$id) {
            if ($app->widget($id) instanceof $class) {
                return $id;
            }
        }
        self::fail("no {$class} on screen");
    }

    private function labelText(Application $app): ?string
    {
        for ($id = 1; $id < 100; ++$id) {
            $widget = $app->widget($id);
            if ($widget instanceof Label) {
                return $widget->text;
            }
        }

        return null;
    }

    /** @phpstan-impure it reads the shim's live state */
    private function widgetsInShim(): ?int
    {
        $widgets = $this->shim->diagnostics()['widgets'] ?? null;

        return is_int($widgets) ? $widgets : null;
    }

    private function batches(): int
    {
        $batches = $this->shim->diagnostics()['batches'] ?? 0;

        return is_int($batches) ? $batches : 0;
    }

    /**
     * @param \Closure(): bool $condition
     */
    private function until(\Closure $condition): void
    {
        $deadline = hrtime(true) + 5_000_000_000;
        while (!$condition() && hrtime(true) < $deadline) {
            delay(0.005);
        }
    }

    /** What was logged, with the message of any exception, for a failure message. */
    private function logged(): string
    {
        return implode(' | ', array_map(static function ($record): string {
            $exception = $record->context['exception'] ?? null;

            return $record->message . ($exception instanceof \Throwable ? ': ' . $exception->getMessage() : '');
        }, $this->logs->getRecords()));
    }

    private function assertNoWarnings(): void
    {
        $bad = array_filter($this->logs->getRecords(), static fn($record): bool => $record->level->isAtLeast(LogLevel::Notice));
        self::assertSame([], array_map(static fn($record): string => $record->message, array_values($bad)));
    }

    private static function click(int $widget): ShimEvent
    {
        return new ShimEvent('click', ['type' => 'click', 'window' => 1, 'widget' => $widget, 'button' => 'left', 'x' => 1, 'y' => 1]);
    }
}
