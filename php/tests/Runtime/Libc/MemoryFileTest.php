<?php

declare(strict_types=1);

namespace Raphp\Tests\Runtime\Libc;

use PHPUnit\Framework\TestCase;
use Raphp\Runtime\Libc\LibcException;
use Raphp\Runtime\Libc\MemoryFile;
use Raphp\Tests\Support\Platform;

/** A file in memory (plan P6.5): what is written is what is read, the descriptor never reaches a started process. */
final class MemoryFileTest extends TestCase
{
    protected function setUp(): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || php_uname('m') !== 'x86_64') {
            self::markTestSkipped('memory files are x86_64 Linux only; elsewhere a blob uses a file (D98)');
        }
    }

    public function testItHoldsTheBytesIsCloseOnExecAndGoesAwayWhenClosed(): void
    {
        Platform::requireProc();
        $bytes = random_bytes(3 * 1024 * 1024 + 17); // more than one write's chunk
        $file = MemoryFile::create('raphp-test', $bytes);
        $path = $file->path();
        $descriptor = (int) basename($path);

        self::assertStringStartsWith('/memfd:raphp-test', (string) readlink($path));
        // PHP's own file functions cannot open a memory file's /proc link (F76); another program, as dlopen does, can.
        self::assertSame(hash('sha256', $bytes), self::sumOf($descriptor), 'every byte is there');
        $found = preg_match('/^flags:\s+(\d+)/m', (string) file_get_contents("/proc/self/fdinfo/{$descriptor}"), $flags);
        self::assertSame(1, $found);
        self::assertNotSame(0, octdec($flags[1]) & 0o2000000, 'O_CLOEXEC: a worker started later never inherits it');

        $file->close();
        self::assertFalse(@readlink($path) !== false && str_starts_with((string) @readlink($path), '/memfd:raphp-test'), 'the descriptor is closed');
        $this->expectException(LibcException::class);
        $file->path();
    }

    public function testAnEmptyFileIsAllowed(): void
    {
        $file = MemoryFile::create('raphp-empty', '');

        self::assertSame(hash('sha256', ''), self::sumOf((int) basename($file->path())));
    }

    public function testOpeningAnotherProcesssFileChecksItIsTheOneNamed(): void
    {
        $file = MemoryFile::createEmpty('raphp-open-of');
        $file->append('abc');
        $file->seal();
        $opened = MemoryFile::openOf((int) getmypid(), $file->descriptor(), 'raphp-open-of');
        self::assertSame('abc', stream_get_contents($opened));
        fclose($opened);

        foreach ([[$file->descriptor(), 'raphp-other', 'is not the memory file "raphp-other"'], [987, 'raphp-open-of', 'cannot be looked at']] as [$descriptor, $name, $expected]) {
            try {
                MemoryFile::openOf((int) getmypid(), $descriptor, $name);
                self::fail("opened {$descriptor} as {$name}");
            } catch (LibcException $refused) {
                self::assertStringContainsString($expected, $refused->getMessage());
            }
        }
        $file->close();
    }

    public function testAMissingLibcIsReportedAsSuch(): void
    {
        try {
            MemoryFile::create('x', 'y', 'libnot-a-libc.so.0');
            self::fail('expected a refusal: could not be loaded');
        } catch (LibcException $refusal) {
            self::assertStringContainsString('could not be loaded', $refusal->getMessage());
        }
    }

    /** The sha256 of what the memory file holds, read by another program through this process's /proc entry. */
    private static function sumOf(int $descriptor): string
    {
        exec('sha256sum /proc/' . getmypid() . "/fd/{$descriptor}", $output, $code);
        self::assertSame(0, $code);

        return explode(' ', $output[0] ?? '')[0];
    }
}
