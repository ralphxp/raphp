<?php

declare(strict_types=1);

namespace Raphp\Tests\Stream;

use function Raphp\Async\async;

use Raphp\Async\CancelledException;
use Raphp\Async\DeferredCancellation;

use function Raphp\Async\delay;

use Raphp\Stream\ClosedException;
use Raphp\Stream\PendingReadError;
use Raphp\Stream\ReadableResourceStream;
use Raphp\Stream\StreamException;
use Raphp\Stream\WritableResourceStream;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\Platform;
use Raphp\Tests\Support\SocketPairs;
use Revolt\EventLoop;

/** Raphp's own readable and writable resource streams (plan P10.3), on a pair of connected sockets. */
final class ResourceStreamTest extends AsyncTestCase
{
    /** @var list<resource> */
    private array $open = [];

    protected function tearDown(): void
    {
        foreach ($this->open as $resource) {
            if (is_resource($resource)) {
                fclose($resource);
            }
        }
        $this->open = [];
        parent::tearDown();
    }

    public function testChunksArriveInOrderAndTheEndIsNull(): void
    {
        [$a, $b] = $this->pair();
        $reader = new ReadableResourceStream($a);
        /** @var \ArrayObject<int, bool> $closed */
        $closed = new \ArrayObject();
        $reader->onClose(static function () use ($closed): void {
            $closed[] = true;
        });
        fwrite($b, 'hello ');
        EventLoop::delay(0.02, static function () use ($b): void {
            fwrite($b, 'world');
            fclose($b);
        });

        $read = '';
        while (($chunk = $reader->read()) !== null) {
            $read .= $chunk;
        }

        self::assertSame('hello world', $read);
        self::assertNull($reader->read(), 'still the end');
        self::assertFalse($reader->isReadable());
        self::assertTrue($reader->isClosed());
        delay(0);
        self::assertCount(1, $closed, 'the close callbacks ran once');
    }

    public function testTheEndIsSeenAtOnceWithoutWaiting(): void
    {
        [$a, $b] = $this->pair();
        $reader = new ReadableResourceStream($a);
        fclose($b);
        /** @var \ArrayObject<int, bool> $ran */
        $ran = new \ArrayObject();
        EventLoop::defer(static function () use ($ran): void {
            $ran[] = true;
        });

        self::assertNull($reader->read());

        self::assertCount(0, $ran, 'a closed other side is the end now, not after a turn of the event loop');
    }

    public function testAReadWaitsForBytesAndRespectsItsLimit(): void
    {
        [$a, $b] = $this->pair();
        $reader = new ReadableResourceStream($a);
        EventLoop::delay(0.02, static function () use ($b): void {
            fwrite($b, 'abcdef');
        });

        self::assertSame('abc', $reader->read(limit: 3), 'a waiting read takes at most its limit');
        self::assertSame('def', $reader->read());
        $this->expectException(\InvalidArgumentException::class);
        $reader->read(limit: 0);
    }

    public function testIteratingGivesTheChunks(): void
    {
        [$a, $b] = $this->pair();
        fwrite($b, 'xyz');
        fclose($b);

        self::assertSame('xyz', implode('', iterator_to_array(new ReadableResourceStream($a), false)));
    }

    public function testOneReaderAtATime(): void
    {
        [$a] = $this->pair();
        $reader = new ReadableResourceStream($a);
        $first = async(static fn(): ?string => $reader->read());
        delay(0.01);

        try {
            $reader->read();
            self::fail('a second reader was let in');
        } catch (PendingReadError) {
        }
        $reader->close();
        self::assertNull($first->await(), 'closing ends the waiting read');
    }

    public function testACancelledReadCanBeTriedAgain(): void
    {
        [$a, $b] = $this->pair();
        $reader = new ReadableResourceStream($a);
        $cancel = new DeferredCancellation();
        EventLoop::delay(0.02, static fn() => $cancel->cancel());

        try {
            $reader->read($cancel->getCancellation());
            self::fail('not cancelled');
        } catch (CancelledException) {
        }
        self::assertTrue($reader->isReadable());
        fwrite($b, 'later');
        self::assertSame('later', $reader->read(), 'the stream goes on after a cancelled read');

        $this->expectException(CancelledException::class);
        $reader->read($cancel->getCancellation()); // already cancelled: refused at once
    }

    public function testAFastSourceLetsOtherWorkRun(): void
    {
        $file = fopen('php://temp', 'w+');
        self::assertIsResource($file);
        fwrite($file, str_repeat('x', 1 << 20));
        rewind($file);
        $reader = new ReadableResourceStream($file, 1024);
        /** @var \ArrayObject<int, bool> $ran */
        $ran = new \ArrayObject();
        EventLoop::defer(static function () use ($ran): void {
            $ran[] = true;
        });

        for ($i = 0; $i < 50; $i++) {
            self::assertNotNull($reader->read());
        }

        self::assertCount(1, $ran, 'other work ran while one reader read a fast source');
    }

    public function testTheCountStartsAgainAfterTheLoopHasRun(): void
    {
        $file = fopen('php://temp', 'w+');
        self::assertIsResource($file);
        fwrite($file, str_repeat('x', 1 << 16));
        rewind($file);
        $reader = new ReadableResourceStream($file, 1024);
        for ($i = 0; $i < 8; $i++) {
            $reader->read();
        }
        delay(0); // the loop runs other work: the reader has not starved it
        /** @var \ArrayObject<int, bool> $ran */
        $ran = new \ArrayObject();
        EventLoop::defer(static function () use ($ran): void {
            $ran[] = true;
        });

        for ($i = 0; $i < 8; $i++) {
            $reader->read();
        }

        self::assertCount(0, $ran, 'eight reads since the loop last ran: no need to stop yet');
    }

    public function testABigWriteWaitsForTheOtherSideAndKeepsTheOrder(): void
    {
        [$a, $b] = $this->pair();
        $writer = new WritableResourceStream($a);
        $reader = new ReadableResourceStream($b);
        $big = random_bytes(4 << 20);
        $first = async(static fn() => $writer->write($big));
        $second = async(static fn() => $writer->write('end'));
        $received = async(static function () use ($reader): string {
            $all = '';
            while (($chunk = $reader->read()) !== null) {
                $all .= $chunk;
            }

            return $all;
        });

        $first->await();
        $second->await();
        $writer->end();

        self::assertSame($big . 'end', $received->await(), 'every byte, in the order written, then the end');
        self::assertFalse($writer->isWritable());
        self::assertTrue($writer->isClosed());
    }

    public function testEndWritesWhatIsQueuedFirst(): void
    {
        [$a, $b] = $this->pair();
        $writer = new WritableResourceStream($a);
        $reader = new ReadableResourceStream($b);
        $big = str_repeat('q', 2 << 20);
        async(static fn() => $writer->write($big));
        delay(0);
        $writer->end();
        self::assertFalse($writer->isWritable());
        try {
            $writer->write('too late'); // the queue is not written yet: still refused
            self::fail('a write after end() was taken');
        } catch (ClosedException) {
        }

        $all = '';
        while (($chunk = $reader->read()) !== null) {
            $all .= $chunk;
        }
        self::assertSame(strlen($big), strlen($all));
        $this->expectException(ClosedException::class);
        $writer->write('more');
    }

    public function testClosingFailsTheWritesStillQueued(): void
    {
        [$a] = $this->pair();
        $writer = new WritableResourceStream($a);
        $pending = async(static fn() => $writer->write(str_repeat('z', 8 << 20)));
        delay(0.01);
        /** @var \ArrayObject<int, bool> $closed */
        $closed = new \ArrayObject();
        $writer->onClose(static function () use ($closed): void {
            $closed[] = true;
        });

        $writer->close();

        try {
            $pending->await();
            self::fail('the queued write succeeded');
        } catch (ClosedException) {
        }
        delay(0);
        self::assertCount(1, $closed);
    }

    public function testWritingToAGoneOtherSideFails(): void
    {
        [$a, $b] = $this->pair();
        $writer = new WritableResourceStream($a);
        fclose($b);

        $this->expectException(StreamException::class);
        for ($i = 0; $i < 100; $i++) {
            $writer->write(str_repeat('w', 65536)); // the first may still go into the buffer
        }
    }

    /**
     * F122: a queued write that fails in the watcher (the reader of a pipe gone mid-write, as a command that exits
     * without reading its input) closed the pipe but left the watcher on, so the loop's next select met a closed stream.
     */
    public function testAPipeWhoseReaderGoesMidWriteLeavesNoWatcherOnAClosedStream(): void
    {
        Platform::requireSignals();
        $fifo = sys_get_temp_dir() . '/raphp-f122-' . bin2hex(random_bytes(6));
        self::assertTrue(posix_mkfifo($fifo, 0o600));
        try {
            $reader = fopen($fifo, 'r+'); // read and write: opening does not wait for the other end
            self::assertIsResource($reader);
            $pipe = fopen($fifo, 'w');
            self::assertIsResource($pipe);
            $stream = new WritableResourceStream($pipe);
            $write = async(static fn() => $stream->write(str_repeat('x', 1_000_000))); // fills the pipe, the rest queued

            delay(0.02);
            fclose($reader);
            try {
                $write->await();
                self::fail('the write should fail');
            } catch (StreamException) {
            }
            delay(0.05); // the loop runs on: no select over the closed pipe

            self::assertTrue($stream->isClosed());
            self::assertSame([], $this->loopErrors);
        } finally {
            unlink($fifo);
        }
    }

    public function testAStreamNobodyHoldsLeavesNoWatcherBehind(): void
    {
        [$a, $b] = $this->pair();
        $before = EventLoop::getIdentifiers();
        $reader = new ReadableResourceStream($a);
        $writer = new WritableResourceStream($b);
        self::assertCount(2, array_diff(EventLoop::getIdentifiers(), $before));

        unset($reader, $writer);

        self::assertSame([], array_values(array_diff(EventLoop::getIdentifiers(), $before)));
    }

    public function testClosingTheReadingSideOfASocketLeavesItsWritingSide(): void
    {
        [$a, $b] = $this->pair();
        $reader = new ReadableResourceStream($a);
        $writer = new WritableResourceStream($a);
        $reader->close();

        $writer->write('still here');
        $writer->end();

        self::assertSame('still here', stream_get_contents($b));
    }

    public function testWrongResourcesAreRefused(): void
    {
        $readOnly = fopen('php://memory', 'r');
        self::assertIsResource($readOnly);
        $this->open[] = $readOnly;
        foreach ([static fn() => new ReadableResourceStream('not a resource'), static fn() => new WritableResourceStream($readOnly), static fn() => new ReadableResourceStream($readOnly, 0)] as $make) {
            try {
                $make();
                self::fail('accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @return array{resource, resource} */
    private function pair(): array
    {
        $pair = SocketPairs::create();
        $this->open = [...$this->open, ...$pair];

        return [$pair[0], $pair[1]];
    }
}
