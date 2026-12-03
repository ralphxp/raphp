<?php

declare(strict_types=1);

namespace Raphp\Async\Internal;

use Closure;
use Error;
use Raphp\Async\Future;
use Raphp\Async\UnhandledFutureError;
use Revolt\EventLoop;
use Throwable;

/**
 * The result a {@see Future} waits for, shared with whatever completes it.
 *
 * Callbacks are queued on the event loop, never run inside complete() or error(), so whoever completes a future is
 * never re-entered. A failure nothing subscribed to is thrown into the loop when the state is destroyed
 * ({@see UnhandledFutureError}).
 *
 * @internal
 *
 * @template T
 */
final class FutureState
{
    /** @var non-empty-string */
    private static string $nextId = 'a';

    private bool $complete = false;

    private bool $handled = false;

    /** @var array<string, Closure(?Throwable, mixed, string): void> */
    private array $callbacks = [];

    /** @var T|null */
    private mixed $result = null;

    private ?Throwable $error = null;

    private ?string $origin = null;

    public function __construct()
    {
        // Where the future was made, for the unhandled-failure message: only when assertions run and it is asked for.
        assert($this->recordOrigin());
    }

    public function __destruct()
    {
        if ($this->error !== null && !$this->handled) {
            $error = new UnhandledFutureError($this->error, $this->origin);
            EventLoop::queue(static fn() => throw $error);
        }
    }

    /**
     * @param Closure(?Throwable, mixed, string): void $callback called once, from the loop, with the error or the value
     */
    public function subscribe(Closure $callback): string
    {
        $id = self::$nextId;
        self::$nextId = str_increment($id);
        $this->handled = true; // even if unsubscribed later: someone looked

        if ($this->complete) {
            EventLoop::queue($callback, $this->error, $this->result, $id);
        } else {
            $this->callbacks[$id] = $callback;
        }

        return $id;
    }

    public function unsubscribe(string $id): void
    {
        unset($this->callbacks[$id]);
    }

    /** @param T $value */
    public function complete(mixed $value): void
    {
        if ($this->complete) {
            throw new Error('The future is already complete');
        }
        if ($value instanceof Future) {
            throw new Error('A future cannot complete with another future: await it first');
        }
        $this->result = $value;
        $this->finish();
    }

    public function error(Throwable $error): void
    {
        if ($this->complete) {
            throw new Error('The future is already complete');
        }
        $this->error = $error;
        $this->finish();
    }

    public function isComplete(): bool
    {
        return $this->complete;
    }

    public function ignore(): void
    {
        $this->handled = true;
    }

    private function finish(): void
    {
        $this->complete = true;
        foreach ($this->callbacks as $id => $callback) {
            EventLoop::queue($callback, $this->error, $this->result, $id);
        }
        $this->callbacks = [];
    }

    private function recordOrigin(): bool
    {
        if (getenv('RAPHP_DEBUG_FUTURES') === '1') {
            $lines = [];
            foreach (array_slice(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 2) as $index => $frame) {
                $lines[] = "#{$index} " . ($frame['file'] ?? '[internal]') . ':' . ($frame['line'] ?? 0) . ' ' . ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'] . '()';
            }
            $this->origin = implode("\n", $lines);
        }

        return true;
    }
}
