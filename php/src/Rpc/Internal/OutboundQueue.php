<?php

declare(strict_types=1);

namespace Raphp\Rpc\Internal;

use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Error\WorkerUnavailableException;
use SplQueue;

/**
 * Encoded messages waiting for the one fiber that writes them, in the order they were added.
 *
 * Senders that may wait use {@see self::push()}, which waits while the queue is full. The read
 * loop must never wait on a write (two peers that both do would block each other), so it uses
 * {@see self::pushNow()}, which never waits. That path is bounded too: it may fill a reserve
 * beyond the capacity, and past the reserve it refuses, so a peer that sends and never reads
 * cannot make the queue grow without end. A message pushed with a key is added only if none with
 * that key is still waiting, so repeated pings cost one pong, not one each.
 *
 * Bytes are bounded as well as messages (F48, R26, plan P8.3): {@see self::push()} waits while the
 * lines waiting hold `maxBytes` or more (an empty queue holds none, so one line larger than the
 * budget still goes). A sender that passes a closure is admitted first and encodes after, without
 * waiting in between: a sender held back does not hold its encoded line. So the queue holds at most
 * `maxBytes` plus one line, however many senders wait.
 *
 * @internal
 */
final class OutboundQueue
{
    /** @var SplQueue<array{string, string|null}> */
    private SplQueue $items;

    /** @var array<string, true> keys of the messages waiting that were pushed with a key */
    private array $keys = [];

    private bool $closed = false;

    /** The bytes of the lines waiting. */
    private int $bytes = 0;

    private bool $finishing = false;

    private readonly WaitList $space;

    private readonly WaitList $readers;

    /**
     * @param int $capacity messages that may wait before {@see self::push()} waits
     * @param int $reserve extra messages {@see self::pushNow()} may add beyond the capacity
     * @param int $maxBytes bytes that may wait before {@see self::push()} waits (one line always goes)
     */
    public function __construct(private readonly int $capacity, private readonly int $reserve = 0, private readonly int $maxBytes = PHP_INT_MAX)
    {
        $this->items = new SplQueue();
        $this->space = new WaitList();
        $this->readers = new WaitList();
    }

    /**
     * Adds a line, waiting while the queue is full by count or by bytes. Given a closure, the line is
     * made only once there is room, and added without waiting in between.
     *
     * @param string|\Closure(): string $line
     *
     * @throws WorkerUnavailableException when the queue is closed
     * @throws CancelledException
     */
    public function push(string|\Closure $line, ?Cancellation $cancellation = null): void
    {
        while (!$this->closed && !$this->finishing && !$this->hasRoom()) {
            $this->space->wait($cancellation);
        }

        if ($this->closed || $this->finishing) {
            throw new WorkerUnavailableException('the connection is closed');
        }

        try {
            $made = is_string($line) ? $line : $line();
        } catch (\Throwable $error) {
            $this->space->wakeOne();   // the room this sender was woken for goes to the next one

            throw $error;
        }

        if (!$this->pushNow($made)) {
            throw new WorkerUnavailableException('the connection is closed');
        }

        if ($this->hasRoom()) {
            $this->space->wakeOne();   // a line taken may have freed room for more than one sender
        }
    }

    /** The bytes of the lines waiting (for tests and diagnostics). */
    public function bytes(): int
    {
        return $this->bytes;
    }

    /**
     * Adds a line without ever waiting.
     *
     * @param string|null $key when given, the line is dropped as a duplicate if a line with this key is still waiting
     *
     * @return bool false when the line was refused: the queue is closed, or full beyond its reserve
     */
    public function pushNow(string $line, ?string $key = null): bool
    {
        if ($this->closed || $this->finishing) {
            return false;
        }

        if ($key !== null && isset($this->keys[$key])) {
            return true;
        }

        if ($this->items->count() >= $this->capacity + $this->reserve) {
            return false;
        }

        $this->items->enqueue([$line, $key]);
        $this->bytes += strlen($line);
        if ($key !== null) {
            $this->keys[$key] = true;
        }

        $this->readers->wakeOne();

        return true;
    }

    /**
     * Waits for the next line. Returns null once the queue is closed.
     */
    public function pop(): ?string
    {
        while ($this->items->isEmpty()) {
            if ($this->closed || $this->finishing) {
                return null;
            }

            $this->readers->wait();
        }

        [$line, $key] = $this->items->dequeue();
        $this->bytes -= strlen($line);
        if ($key !== null) {
            unset($this->keys[$key]);
        }

        $this->space->wakeOne();

        return $line;
    }

    /**
     * Room for a sender that may wait: under the capacity and under the byte budget. An empty queue holds no bytes,
     * and the budget is at least 1, so a line larger than the budget still goes once the queue is empty.
     */
    private function hasRoom(): bool
    {
        return $this->items->count() < $this->capacity && $this->bytes < $this->maxBytes;
    }

    /**
     * Accepts nothing more but keeps what is waiting: the writer takes it all, then gets null.
     * Senders that wait for room are refused. Used to send a last message before closing.
     */
    public function finish(): void
    {
        $this->finishing = true;
        $this->space->wakeAll();
        $this->readers->wakeAll();
    }

    /**
     * Drops what is waiting and wakes everyone: senders are refused, the writer gets null.
     */
    public function close(): void
    {
        $this->closed = true;
        $this->items = new SplQueue();
        $this->bytes = 0;
        $this->keys = [];
        $this->space->wakeAll();
        $this->readers->wakeAll();
    }
}
