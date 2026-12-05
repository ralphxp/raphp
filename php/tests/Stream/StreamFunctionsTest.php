<?php

declare(strict_types=1);

namespace Raphp\Tests\Stream;

use function Raphp\Async\async;

use Raphp\Async\CancelledException;
use Raphp\Async\DeferredCancellation;

use function Raphp\Async\delay;
use function Raphp\Stream\buffer;

use Raphp\Stream\BufferException;
use Raphp\Stream\PendingReadError;

use function Raphp\Stream\pipe;

use Raphp\Stream\ReadableBuffer;
use Raphp\Stream\ReadableIterableStream;
use Raphp\Stream\ReadableStream;
use Raphp\Stream\ReadsInChunks;

use function Raphp\Stream\splitLines;

use Raphp\Stream\StreamException;
use Raphp\Stream\WritableResourceStream;
use Raphp\Tests\Support\AsyncTestCase;

/** `buffer()`, `pipe()`, `splitLines()` and `ReadableBuffer` (plan P10.3). */
final class StreamFunctionsTest extends AsyncTestCase
{
    public function testAReadableBuffer(): void
    {
        $stream = new ReadableBuffer('abc');
        $closed = 0;
        $stream->onClose(static function () use (&$closed): void {
            ++$closed;
        });
        self::assertTrue($stream->isReadable());
        self::assertSame('abc', $stream->read());
        self::assertNull($stream->read());
        self::assertTrue($stream->isClosed());
        delay(0);
        self::assertSame(1, $closed);

        $empty = new ReadableBuffer('');
        self::assertFalse($empty->isReadable());
        self::assertNull($empty->read());
    }

    public function testAnIterableStreamWhoseReadIsCancelledGoesOn(): void
    {
        $stream = new ReadableIterableStream((static function (): \Generator {
            yield 'first';
            delay(0.05);
            yield 'second';
        })());
        self::assertSame('first', $stream->read());
        $cancel = new DeferredCancellation();
        \Revolt\EventLoop::delay(0.01, static fn() => $cancel->cancel());

        try {
            $stream->read($cancel->getCancellation());
            self::fail('not cancelled');
        } catch (CancelledException) {
        }

        self::assertTrue($stream->isReadable());
        self::assertSame('second', $stream->read(), 'the chunk the cancelled read waited for');
        self::assertNull($stream->read());
    }

    public function testAnIterableStreamRefusesASecondReaderAndAChunkThatIsNoString(): void
    {
        $slow = new ReadableIterableStream((static function (): \Generator {
            delay(0.02);
            yield 'x';
        })());
        $first = async(static fn(): ?string => $slow->read());
        delay(0.005);
        try {
            $slow->read();
            self::fail('a second reader was let in');
        } catch (PendingReadError) {
        }
        self::assertSame('x', $first->await());

        $odd = new ReadableIterableStream(['fine', 42]);
        self::assertSame('fine', $odd->read());
        try {
            $odd->read();
            self::fail('took an int');
        } catch (StreamException $exception) {
            self::assertSame('a chunk of a stream is a string, not int', $exception->getMessage());
        }
        $this->expectException(StreamException::class);
        $odd->read(); // the stream has failed for good
    }

    public function testBufferAndItsLimit(): void
    {
        self::assertSame('abcdef', buffer(self::chunks('ab', 'cd', 'ef')));
        self::assertSame('abcd', buffer(self::chunks('ab', 'cd'), limit: 4), 'exactly the limit is fine');
        try {
            buffer(self::chunks('ab', 'cd', 'ef'), limit: 3);
            self::fail('over the limit');
        } catch (BufferException $exception) {
            self::assertSame('abcd', $exception->getBuffer(), 'what was read is kept');
        }
    }

    public function testPipe(): void
    {
        $sink = fopen('php://memory', 'w+');
        self::assertIsResource($sink);

        self::assertSame(6, pipe(self::chunks('ab', '', 'cdef'), new WritableResourceStream($sink)));
        rewind($sink);
        self::assertSame('abcdef', stream_get_contents($sink));
    }

    public function testSplitLinesHowEverTheChunksCutThem(): void
    {
        self::assertSame(['one', 'two', 'three', '', 'four'], iterator_to_array(splitLines(self::chunks("on", "e\r", "\ntwo\nthr", "ee\n\nfo", "ur")), false));
        self::assertSame(['a'], iterator_to_array(splitLines(self::chunks("a\n")), false), 'no empty line after the last ending');
        self::assertSame([], iterator_to_array(splitLines(self::chunks()), false));
    }

    private static function chunks(string ...$chunks): ReadableStream
    {
        return new class (array_values($chunks)) implements ReadableStream, \IteratorAggregate {
            use ReadsInChunks;

            /** @param list<string> $chunks */
            public function __construct(private array $chunks) {}

            public function read(?\Raphp\Async\Cancellation $cancellation = null): ?string
            {
                return array_shift($this->chunks);
            }

            public function isReadable(): bool
            {
                return $this->chunks !== [];
            }

            public function close(): void
            {
                $this->chunks = [];
            }

            public function isClosed(): bool
            {
                return $this->chunks === [];
            }

            public function onClose(\Closure $onClose): void {}
        };
    }
}
