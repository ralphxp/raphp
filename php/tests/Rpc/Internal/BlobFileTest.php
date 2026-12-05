<?php

declare(strict_types=1);

namespace Raphp\Tests\Rpc\Internal;

use PHPUnit\Framework\TestCase;
use Raphp\Error\InvalidParamsException;
use Raphp\Rpc\Blob;
use Raphp\Rpc\Internal\BlobFile;
use Raphp\Runtime\Libc\LibcException;

/**
 * The blob file (D98): where a blob waits on a system without memory files. Run on every system: the folder is named
 * after a pid, so these tests use one of their own that no master has.
 */
final class BlobFileTest extends TestCase
{
    private int $pid;

    protected function setUp(): void
    {
        $this->pid = 4_000_000 + random_int(0, 99_999); // above any real pid: the folder is the test's own
    }

    protected function tearDown(): void
    {
        $directory = BlobFile::directory($this->pid);
        foreach ((array) @scandir($directory) as $entry) {
            if (is_string($entry) && $entry !== '.' && $entry !== '..') {
                @chmod("{$directory}/{$entry}", 0o600);
                @unlink("{$directory}/{$entry}");
            }
        }
        @chmod($directory, 0o700);
        @rmdir($directory);
    }

    private static function blobName(): string
    {
        return 'raphp-blob-' . bin2hex(random_bytes(8));
    }

    public function testWrittenBytesAreReadBackFromTheStartAndTheFileGoesWhenClosed(): void
    {
        $name = self::blobName();
        $file = BlobFile::create($name, $this->pid);
        $file->append('hello ');
        $file->append(str_repeat('x', (1 << 20) + 5)); // more than one write
        $file->seal();
        self::assertSame(6 + (1 << 20) + 5, $file->size());

        $stream = BlobFile::openOf($this->pid, $name);
        self::assertSame('hello ' . str_repeat('x', (1 << 20) + 5), stream_get_contents($stream));
        fclose($stream);

        $path = BlobFile::directory($this->pid) . "/{$name}";
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertSame(0o700, fileperms(BlobFile::directory($this->pid)) & 0o777, 'the folder is this user\'s alone');
            self::assertSame(0o400, fileperms($path) & 0o777, 'read-only once written');
        }

        $file->close();
        self::assertFileDoesNotExist($path);
        $this->expectException(LibcException::class);
        $this->expectExceptionMessageMatches('/is not there \(the master let it go\)/');
        BlobFile::openOf($this->pid, $name);
    }

    public function testAppendingAfterTheSealIsRefusedAndAnEmptyFileIsAllowed(): void
    {
        $file = BlobFile::create($name = self::blobName(), $this->pid);
        $file->seal();
        $file->seal(); // twice is harmless
        self::assertSame('', stream_get_contents(BlobFile::openOf($this->pid, $name)));

        $this->expectException(LibcException::class);
        $this->expectExceptionMessageMatches('/already written/');
        $file->append('late');
    }

    public function testANameThatIsNotABlobFilesIsRefusedBothWays(): void
    {
        foreach (['../etc/passwd', 'raphp-blob-0123', 'raphp-blob-0123456789abcdef/../x', "raphp-blob-0123456789abcdef\n"] as $name) {
            try {
                BlobFile::openOf($this->pid, $name);
                self::fail("opened {$name}");
            } catch (LibcException $error) {
                self::assertStringContainsString('is not a blob file\'s name', $error->getMessage());
            }
            try {
                BlobFile::create($name, $this->pid);
                self::fail("made {$name}");
            } catch (LibcException $error) {
                self::assertStringContainsString('is not a blob file\'s name', $error->getMessage());
            }
        }
    }

    public function testAFileOfThatNameIsNeverOverwritten(): void
    {
        $name = self::blobName();
        $kept = BlobFile::create($name, $this->pid); // held: a blob file let go is deleted
        $kept->seal();
        chmod(BlobFile::directory($this->pid) . "/{$name}", 0o600); // writable: only the exclusive open refuses it

        $this->expectException(LibcException::class);
        $this->expectExceptionMessageMatches('/cannot be made/');
        BlobFile::create($name, $this->pid);
    }

    public function testAFolderOthersCanEnterIsRefused(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows has no modes: the temporary folder is the user\'s own');
        }
        $name = self::blobName();
        $kept = BlobFile::create($name, $this->pid); // held: a blob file let go is deleted
        $kept->seal();
        chmod(BlobFile::directory($this->pid), 0o750); // the group alone is already too many

        try {
            BlobFile::openOf($this->pid, $name);
            self::fail('a folder others can enter was trusted');
        } catch (LibcException $error) {
            self::assertStringContainsString('is not this user\'s alone', $error->getMessage());
        }
        $this->expectException(LibcException::class);
        BlobFile::create(self::blobName(), $this->pid);
    }

    public function testAReferenceToAProcessWithoutBlobsFindsNoFolder(): void
    {
        $this->expectException(LibcException::class);
        $this->expectExceptionMessageMatches('/is not there \(no blob of that process\)/');
        BlobFile::openOf($this->pid, self::blobName());
    }

    public function testAFolderThatIsALinkIsRefused(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('a symbolic link needs a privilege on Windows');
        }
        $target = sys_get_temp_dir() . '/raphp-blob-target-' . bin2hex(random_bytes(4));
        mkdir($target, 0o700);
        symlink($target, BlobFile::directory($this->pid));

        try {
            $this->expectException(LibcException::class);
            $this->expectExceptionMessageMatches('/is not a folder/');
            BlobFile::create(self::blobName(), $this->pid);
        } finally {
            unlink(BlobFile::directory($this->pid));
            rmdir($target);
        }
    }

    public function testAWorkerTakesAReferenceWithoutADescriptorFromItsParent(): void
    {
        if (!\function_exists('posix_getppid')) {
            self::markTestSkipped('the parent cannot be told on Windows');
        }
        $this->pid = posix_getppid(); // the folder of this process's parent, as a worker sees its master's
        $name = self::blobName();
        $file = BlobFile::create($name, $this->pid);
        $file->append('from the master');
        $file->seal();

        $blob = Blob::fromParam([Blob::MARKER => ['pid' => $this->pid, 'name' => $name, 'size' => 15]]);
        self::assertSame('from the master', $blob->buffer());
        self::assertSame(15, $blob->size());

        try {
            Blob::fromParam([Blob::MARKER => ['pid' => $this->pid, 'name' => $name, 'size' => 16]]);
            self::fail('a size other than the file\'s was accepted');
        } catch (InvalidParamsException $error) {
            self::assertStringContainsString('not the size its reference says', $error->getMessage());
        }
        try {
            Blob::fromParam([Blob::MARKER => ['pid' => $this->pid, 'fd' => 'x', 'name' => $name, 'size' => 15]]);
            self::fail('a descriptor that is not a number was accepted');
        } catch (InvalidParamsException $error) {
            self::assertSame('not a blob reference', $error->getMessage());
        }

        $file->close();
        $this->expectException(InvalidParamsException::class);
        $this->expectExceptionMessageMatches('/the blob cannot be read\: the blob file/');
        Blob::fromParam([Blob::MARKER => ['pid' => $this->pid, 'name' => $name, 'size' => 15]]);
    }
}
