<?php

declare(strict_types=1);

namespace Raphp\Tests\Rpc\Internal;

use Raphp\Rpc\Blob;
use Raphp\Rpc\Internal\BlobStream;
use Raphp\Stream\StreamException;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\ShimFixture;

final class BlobStreamTest extends AsyncTestCase
{
    public function testTheBytesComeInChunksOfOneMebibyte(): void
    {
        $stream = new BlobStream(self::handleWith(str_repeat('z', 2 * 1024 * 1024 + 5)), 2 * 1024 * 1024 + 5);
        $sizes = [];
        foreach ($stream as $chunk) {
            $sizes[] = strlen($chunk);
        }

        self::assertSame([1024 * 1024, 1024 * 1024, 5], $sizes);
        self::assertTrue($stream->isClosed());
    }

    public function testAFileShorterThanAnnouncedFails(): void
    {
        $stream = new BlobStream(self::handleWith('12345'), 10);
        self::assertSame('12345', $stream->read());

        try {
            $stream->read();
            self::fail('a short file was taken');
        } catch (StreamException $error) {
            self::assertSame('the blob ended after 5 of 10 bytes', $error->getMessage());
        }
    }

    public function testAFileLongerThanAnnouncedFails(): void
    {
        $stream = new BlobStream(self::handleWith('12345'), 3);

        try {
            $stream->read();
            self::fail('a long file was taken');
        } catch (StreamException $error) {
            self::assertSame('the blob has more than the 3 bytes announced', $error->getMessage());
        }
    }

    public function testReadingABlobLeavesNoDescriptorBehind(): void
    {
        $blob = Blob::fromString('some bytes');
        $before = self::openDescriptors();
        for ($i = 0; $i < 20; ++$i) {
            self::assertSame('some bytes', $blob->buffer());
        }

        self::assertSame($before, self::openDescriptors());
        $blob->close();
    }

    /** @return resource */
    private static function handleWith(string $bytes)
    {
        $handle = fopen('php://memory', 'w+b');
        self::assertIsResource($handle);
        fwrite($handle, $bytes);
        rewind($handle);

        return $handle;
    }

    private static function openDescriptors(): int
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows has no descriptor table to count');
        }

        return count(ShimFixture::descriptors()); // /proc/self/fd, or /dev/fd on macOS
    }
}
