<?php

declare(strict_types=1);

namespace Raphp\Http;

use Amp\Http\Server\Session\SessionStorage;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Raphp\Core\Clock\SystemClock;

/**
 * Sessions kept in the master's memory (plan P9.2), the default for {@see Sessions}: the master is one process, so
 * every request sees the same sessions. Bounded twice: a session not used for `$lifetime` seconds is dropped, and
 * past `$maxSessions` the least recently used one is dropped to make room. Memory is bounded by both (Amp's
 * `LocalCache` is not used: it keeps a record of every evicted entry until its lifetime ends). Sessions do not survive
 * a restart.
 *
 * Values are stored serialized, so a session holds a copy: changing an object after setting it changes nothing
 * stored. Implements Amp's `SessionStorage`, as any other storage for {@see Sessions} does.
 */
final class MemorySessionStorage implements SessionStorage, \Countable
{
    /** @var array<string, array{int, string}> by id: when it expires and its serialized data, the least recently used first */
    private array $sessions = [];

    private readonly ClockInterface $clock;

    /**
     * @param int $maxSessions the most sessions kept; the least recently used goes first
     * @param int $lifetime seconds a session is kept after its last use; {@see Sessions} also checks its own idle limit
     *
     * @throws InvalidArgumentException when a limit is below 1
     */
    public function __construct(
        private readonly int $maxSessions = 10_000,
        private readonly int $lifetime = Sessions::IDLE_TIMEOUT,
        ?ClockInterface $clock = null,
    ) {
        if ($maxSessions < 1 || $lifetime < 1) {
            throw new InvalidArgumentException("a session store keeps at least 1 session for at least 1 second, not {$maxSessions} for {$lifetime}");
        }
        $this->clock = $clock ?? new SystemClock();
    }

    /** @return array<array-key, mixed> */
    public function read(string $id): array
    {
        $now = $this->clock->now()->getTimestamp();
        $this->sweep($now);
        $stored = $this->sessions[$id] ?? null;
        if ($stored === null) {
            return [];
        }
        // used now: to the end of the line, with a new expiry
        unset($this->sessions[$id]);
        $this->sessions[$id] = [$now + $this->lifetime, $stored[1]];
        $data = unserialize($stored[1]);

        return is_array($data) ? $data : [];
    }

    /** @param array<array-key, mixed> $data */
    public function write(string $id, array $data): void
    {
        unset($this->sessions[$id]);
        if ($data === []) {
            return;
        }
        $now = $this->clock->now()->getTimestamp();
        $this->sweep($now);
        $oldest = array_key_first($this->sessions);
        if ($oldest !== null && count($this->sessions) >= $this->maxSessions) {
            unset($this->sessions[$oldest]);
        }
        $this->sessions[$id] = [$now + $this->lifetime, serialize($data)];
    }

    /** How many sessions are kept now. */
    public function count(): int
    {
        return count($this->sessions);
    }

    /**
     * Drops the expired sessions. They are at the front: every session lives `$lifetime` after its last use, and the
     * least recently used comes first.
     */
    private function sweep(int $now): void
    {
        foreach ($this->sessions as $id => [$expires]) {
            if ($expires > $now) {
                return;
            }
            unset($this->sessions[$id]);
        }
    }
}
