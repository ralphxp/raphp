<?php

declare(strict_types=1);

namespace Raphp\Http\Internal;

use Closure;
use LogicException;
use Raphp\Http\SessionStorage;

/**
 * One request's view of a session: its id, its values, and whether this request holds its lock. Read when locked,
 * written on commit. An id is 48 base64url characters, 288 random bits; one the browser sends in any other shape is
 * not looked up.
 *
 * @internal used by {@see \Raphp\Http\Session}
 */
final class SessionState
{
    private ?string $id;

    /** @var array<array-key, mixed> */
    private array $data = [];

    /** @var (Closure(): void)|null */
    private ?Closure $release = null;

    public function __construct(private readonly KeyedLocks $locks, private readonly SessionStorage $storage, ?string $sent)
    {
        $this->id = $sent !== null && preg_match('/\A[A-Za-z0-9_-]{48}\z/', $sent) === 1 ? $sent : null;
    }

    public static function newId(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(36)), '+/', '-_'), '=');
    }

    public function getId(): ?string
    {
        return $this->id;
    }

    public function isLocked(): bool
    {
        return $this->release !== null;
    }

    /** Takes the session's lock and reads it; a session with no id gets a new one, empty. */
    public function lock(): void
    {
        if ($this->release !== null) {
            return;
        }
        if ($this->id === null) {
            $this->id = self::newId();
            $this->release = $this->locks->acquire($this->id);
            $this->data = [];

            return;
        }
        $this->release = $this->locks->acquire($this->id);
        $this->data = $this->storage->read($this->id);
    }

    /** Writes the values and lets the lock go; with no values left, the session is deleted and has no id. */
    public function commit(): void
    {
        $this->assertLocked();
        \assert($this->id !== null);
        $this->storage->write($this->id, $this->data);
        $this->unlockAll();
        if ($this->data === []) {
            $this->id = null;
        }
    }

    /** Deletes the session: its values, its stored copy, its id. */
    public function destroy(): void
    {
        $this->assertLocked();
        $this->data = [];
        $this->commit();
    }

    /** Moves the values to a new id under a new lock; the old id is deleted. */
    public function regenerate(): void
    {
        $this->assertLocked();
        \assert($this->id !== null);
        $old = $this->id;
        $oldRelease = $this->release;
        $this->id = self::newId();
        $this->release = $this->locks->acquire($this->id);
        $this->storage->write($this->id, $this->data);
        $this->storage->write($old, []);
        if ($oldRelease !== null) {
            $oldRelease();
        }
    }

    /** Lets the lock go without writing. */
    public function unlockAll(): void
    {
        $release = $this->release;
        $this->release = null;
        if ($release !== null) {
            $release();
        }
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    public function get(string $key): mixed
    {
        return $this->data[$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        $this->assertLocked();
        $this->data[$key] = $value;
    }

    public function unset(string $key): void
    {
        $this->assertLocked();
        unset($this->data[$key]);
    }

    /** @return array<array-key, mixed> */
    public function getData(): array
    {
        return $this->data;
    }

    private function assertLocked(): void
    {
        if ($this->release === null) {
            throw new LogicException('the session is not locked');
        }
    }
}
