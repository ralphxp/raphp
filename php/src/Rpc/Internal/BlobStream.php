<?php

declare(strict_types=1);

namespace Raphp\Rpc\Internal;

use Amp\ByteStream\ReadableStream;
use Amp\ByteStream\ReadableStreamIteratorAggregate;
use Amp\ByteStream\StreamException;
use Amp\Cancellation;
use Closure;
use IteratorAggregate;

use function Raphp\Async\delay;

use Raphp\Async\Internal\AmpBridge;
use Revolt\EventLoop;

/**
 * A blob's bytes, read from its memory file 1 MiB at a time. Reading memory does not wait on a device, but a copy of
 * 1 MiB still takes a little time, so the loop gets a turn before each chunk after the first. The bytes read must add
 * up to the size the reference announced.
 *
 * @internal
 *
 * @implements IteratorAggregate<int, string>
 */
final class BlobStream implements ReadableStream, IteratorAggregate
{
    use ReadableStreamIteratorAggregate;

    private const int CHUNK = 1 << 20;

    private int $read = 0;

    /** @var list<Closure(): void> */
    private array $onClose = [];

    /**
     * @param resource|null $handle
     */
    public function __construct(private mixed $handle, private readonly int $size) {}

    public function __destruct()
    {
        $this->close();
    }

    /** @throws StreamException when the file ends before, or goes on after, the size announced */
    public function read(?Cancellation $cancellation = null): ?string
    {
        if (!is_resource($this->handle)) {
            return null;
        }
        if ($this->read > 0) {
            delay(0, cancellation: AmpBridge::optional($cancellation)); // Amp's interface hands an Amp cancellation
            if ($this->closedMeanwhile()) {
                return null;   // closed by another fiber during the turn
            }
        }
        $chunk = stream_get_contents($this->handle, self::CHUNK);   // fread on php://fd stops at 8 KiB
        if ($chunk === false || $chunk === '') {
            $complete = $this->read === $this->size;
            $this->close();
            if (!$complete) {
                throw new StreamException("the blob ended after {$this->read} of {$this->size} bytes");
            }

            return null;
        }
        $this->read += strlen($chunk);
        if ($this->read > $this->size) {
            $this->close();

            throw new StreamException("the blob has more than the {$this->size} bytes announced");
        }

        return $chunk;
    }

    private function closedMeanwhile(): bool
    {
        return !is_resource($this->handle);
    }

    public function isReadable(): bool
    {
        return is_resource($this->handle);
    }

    public function close(): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
        $this->handle = null;
        foreach ($this->onClose as $callback) {
            EventLoop::queue($callback);
        }
        $this->onClose = [];
    }

    public function isClosed(): bool
    {
        return !is_resource($this->handle);
    }

    public function onClose(Closure $onClose): void
    {
        if ($this->isClosed()) {
            EventLoop::queue($onClose);

            return;
        }
        $this->onClose[] = $onClose;
    }
}
