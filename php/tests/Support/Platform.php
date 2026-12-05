<?php

declare(strict_types=1);

namespace Raphp\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * What the tests need to know about the system they run on (plan P10.13): a test that is about something only some
 * systems have skips itself on the others and says why, rather than failing for the wrong reason.
 */
final class Platform
{
    /** Skips the test where POSIX signals cannot be sent and caught (Windows has no ext-pcntl or ext-posix). */
    public static function requireSignals(): void
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('posix_kill')) {
            Assert::markTestSkipped('this test sends POSIX signals, which ' . PHP_OS_FAMILY . ' does not have');
        }
    }

    /** Skips the test where there is no /proc to look into a process with (only Linux has it). */
    public static function requireProc(): void
    {
        if (!is_dir('/proc/self/fd')) {
            Assert::markTestSkipped('this test looks into a process through /proc, which ' . PHP_OS_FAMILY . ' does not have');
        }
    }

    /** Skips the test unless it runs on the system it is about. */
    public static function requireSystem(string $family, string $why): void
    {
        if (PHP_OS_FAMILY !== $family) {
            Assert::markTestSkipped("{$why}: a {$family} matter, and this is " . PHP_OS_FAMILY);
        }
    }

    /** The file that reads as empty and swallows what is written. */
    public static function nullDevice(): string
    {
        return PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    }

    /** This process's id: posix_getpid() where there is ext-posix, the same number from getmypid() everywhere. */
    public static function pid(): int
    {
        $pid = getmypid();
        Assert::assertIsInt($pid);

        return $pid;
    }
}
