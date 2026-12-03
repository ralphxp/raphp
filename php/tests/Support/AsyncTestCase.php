<?php

declare(strict_types=1);

namespace Raphp\Tests\Support;

use PHPUnit\Framework\TestCase;

use function Raphp\Async\delay;

use Revolt\EventLoop;
use Throwable;

/**
 * A test case for code that runs in the event loop.
 *
 * - Errors that reach the loop's error handler are collected in {@see self::$loopErrors}, so a test
 *   can assert there were none.
 * - A watchdog stops the whole run if one test waits longer than {@see self::WATCHDOG_SECONDS}, so
 *   a deadlock shows up as a message instead of a hang.
 */
abstract class AsyncTestCase extends TestCase
{
    private const int WATCHDOG_SECONDS = 30;

    /** @var list<Throwable> */
    protected array $loopErrors = [];

    private string $watchdog = '';

    protected function setUp(): void
    {
        $this->loopErrors = [];
        EventLoop::setErrorHandler(function (Throwable $error): void {
            $this->loopErrors[] = $error;
        });
        $name = $this->name();
        $this->watchdog = EventLoop::delay(self::WATCHDOG_SECONDS, static function () use ($name): never {
            fwrite(STDERR, "\nThe test {$name} waited longer than " . self::WATCHDOG_SECONDS . " seconds and was stopped: it is probably deadlocked.\n");

            exit(3);
        });
    }

    protected function tearDown(): void
    {
        EventLoop::cancel($this->watchdog);
        EventLoop::setErrorHandler(null);
    }

    /**
     * How many callbacks of a type the loop holds, referenced (they keep it running) and not.
     *
     * @return array{referenced: int, unreferenced: int}
     */
    protected function loopCallbacks(\Revolt\EventLoop\CallbackType $type): array
    {
        $count = ['referenced' => 0, 'unreferenced' => 0];
        $driver = EventLoop::getDriver();
        foreach ($driver->getIdentifiers() as $id) {
            if ($driver->getType($id) === $type) {
                ++$count[$driver->isReferenced($id) ? 'referenced' : 'unreferenced'];
            }
        }

        return $count;
    }

    /**
     * Waits until the condition holds, polling; returns whether it did within the time.
     *
     * @param \Closure(): bool $condition
     */
    protected function eventually(\Closure $condition, float $seconds = 5.0): bool
    {
        $deadline = hrtime(true) + (int) ($seconds * 1e9);
        while (!$condition()) {
            if (hrtime(true) > $deadline) {
                return false;
            }

            delay(0.01);
        }

        return true;
    }

    /**
     * Lets queued callbacks and destructors run.
     */
    protected function settle(float $seconds = 0.02): void
    {
        delay($seconds);
    }
}
