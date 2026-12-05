<?php

declare(strict_types=1);

namespace Raphp\Tests\Runtime\Libc;

use FFI;
use PHPUnit\Framework\TestCase;
use Raphp\Rpc\Blob;
use Raphp\Runtime\Libc\LibcException;
use Raphp\Runtime\Libc\MemoryFile;
use Raphp\Ui\Ffi\Shim;
use ReflectionClass;

/**
 * The security review (plan P8.4) of memory files and of what holds a native resource: a copy of such an object would
 * close or free what the original still uses, and a memory file another process can rewrite after it was checked
 * is not checked at all.
 */
final class MemoryFileSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || php_uname('m') !== 'x86_64') {
            self::markTestSkipped('memory files are x86_64 Linux only; elsewhere a blob uses a file (D98)');
        }
    }

    public function testWhatHoldsANativeResourceCannotBeCopied(): void
    {
        foreach ([MemoryFile::class, Blob::class, Shim::class] as $class) {
            self::assertFalse((new ReflectionClass($class))->isCloneable(), "{$class}: a clone would close or free what the original still uses");
        }
    }

    public function testAMemoryFileOnceMadeCannotBeChangedThroughProc(): void
    {
        $file = MemoryFile::create('raphp-sealed', 'the checked bytes');
        $libc = FFI::cdef('int open(const char *path, int flags, ...); long write(int fd, const char *buf, unsigned long count); int ftruncate(int fd, long length); int close(int fd);', 'libc.so.6');
        $writable = $libc->open($file->path(), 2 /* O_RDWR */);
        self::assertIsInt($writable);
        try {
            if ($writable >= 0) {   // opening may be allowed; changing must not be
                self::assertSame(-1, $libc->write($writable, 'EVIL', 4), 'written');
                self::assertSame(-1, $libc->ftruncate($writable, 4096), 'grown');
                self::assertSame(-1, $libc->ftruncate($writable, 1), 'shrunk');
            }
        } finally {
            if ($writable >= 0) {
                $libc->close($writable);
            }
        }
        $opened = MemoryFile::openOf((int) getmypid(), $file->descriptor(), 'raphp-sealed');
        self::assertSame('the checked bytes', stream_get_contents($opened));
        fclose($opened);
        $file->close();
    }

    public function testAppendingAfterTheSealIsRefused(): void
    {
        $file = MemoryFile::createEmpty('raphp-sealed-late');
        $file->append('one');
        $file->seal();

        $this->expectException(LibcException::class);
        $file->append('two');
    }

    public function testAnUnsealedMemoryFileIsNotTakenFromAnotherProcess(): void
    {
        $file = MemoryFile::createEmpty('raphp-unsealed');
        $file->append('may still change');
        try {
            MemoryFile::openOf((int) getmypid(), $file->descriptor(), 'raphp-unsealed');
            self::fail('an unsealed memory file was taken');
        } catch (LibcException $refused) {
            self::assertStringContainsString('is not sealed', $refused->getMessage());
        }
        $file->close();
    }
}
