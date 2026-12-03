<?php

declare(strict_types=1);

namespace Raphp\Ui\Batch;

use Closure;
use JsonException;
use Raphp\Ui\Ffi\ShimException;
use Revolt\EventLoop;

/**
 * Collects the shim commands queued during one turn of the event loop and sends them as one batch at the end of it
 * (`docs/protocol/batching.md`).
 *
 * - **Groups are never split.** `queue()` takes a group, such as the commands of one render, and a group always
 *   goes whole into one batch: the shim settles focus only after a batch (F70), and a render half applied is a tree
 *   PHP never asked for.
 * - **Order is kept.** Groups go out in the order they were queued, each in its own order; when they do not all fit
 *   in one batch the next batch carries on, in the same flush.
 * - **Limits.** A batch holds at most `maxCommands` commands and `maxBytes` of JSON (the shim's own limits). A group
 *   larger than that on its own is refused when queued.
 * - **Failures are not hidden.** A failed send at the end of a turn goes to `onFailure` if one is given (the
 *   application, which decides what a dead UI means, D47), otherwise to the event loop's error handler.
 * - **Every error can be traced.** The shim names a failed command by batch and index; `sent()` turns those into the
 *   command and the origin given to `queue()`, until the batch is `settled()` (its `batch.done` was read) or it is
 *   one of more than `remember` batches still unsettled (the oldest is forgotten).
 */
final class CommandBatcher
{
    /** The shim's limits (`docs/protocol/shim-commands.md`, Limits). */
    public const int MAX_COMMANDS = 100_000;

    public const int MAX_BYTES = 8 << 20;

    /** The bytes of `{"batch":N,"commands":[` and `]}` with the largest N the protocol allows. */
    private const int ENVELOPE_BYTES = 40;

    /** @var list<array{commands: list<array<string, mixed>>, origin: string, bytes: int}> */
    private array $queue = [];

    private ?string $scheduled = null;

    /** @var array<int, array{commands: list<array<string, mixed>>, origins: list<array{int, string}>}> by batch id */
    private array $ledger = [];

    /**
     * @param int $maxCommands at least 1
     * @param int $maxBytes more than the batch's envelope (40 bytes)
     * @param int $remember how many unsettled batches to keep for `sent()`, at least 1
     * @param (Closure(ShimException): void)|null $onFailure who hears of a failed send at the end of a turn; without
     *                                                    one it goes to the event loop's error handler
     *
     * @throws \InvalidArgumentException when a limit is too small to send anything
     */
    public function __construct(
        private readonly CommandSink $sink,
        private readonly int $maxCommands = self::MAX_COMMANDS,
        private readonly int $maxBytes = self::MAX_BYTES,
        private readonly int $remember = 256,
        private readonly ?Closure $onFailure = null,
    ) {
        if ($maxCommands < 1 || $maxBytes <= self::ENVELOPE_BYTES || $remember < 1) {
            throw new \InvalidArgumentException('a batch must hold at least one command and more than ' . self::ENVELOPE_BYTES . ' bytes, and at least one batch must be remembered');
        }
    }

    /**
     * Queues a group of commands to go, whole, in the batch sent at the end of this loop turn. An empty group is
     * nothing to send.
     *
     * @param list<array<string, mixed>> $commands
     *
     * @throws InvalidBatchException when the group alone is over a limit, or cannot be encoded
     */
    public function queue(array $commands, string $origin = ''): void
    {
        if ($commands === []) {
            return;
        }
        if (count($commands) > $this->maxCommands) {
            throw new InvalidBatchException(sprintf('%s: %d commands, more than the %d a batch may hold', self::name($origin), count($commands), $this->maxCommands));
        }

        try {
            // The bytes this group adds inside the batch's list: its own list without the brackets.
            $bytes = strlen(json_encode($commands, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) - 2;
        } catch (JsonException $error) {
            throw new InvalidBatchException(self::name($origin) . ': the commands cannot be encoded as JSON: ' . $error->getMessage(), previous: $error);
        }
        if (self::ENVELOPE_BYTES + $bytes > $this->maxBytes) {
            throw new InvalidBatchException(sprintf('%s: %d bytes of JSON, more than the %d a batch may hold', self::name($origin), self::ENVELOPE_BYTES + $bytes, $this->maxBytes));
        }

        $this->queue[] = ['commands' => $commands, 'origin' => $origin, 'bytes' => $bytes];
        $this->scheduled ??= EventLoop::defer(function (): void {
            try {
                $this->flush(); // which also forgets this callback's id
            } catch (ShimException $failure) {
                if ($this->onFailure === null) {
                    throw $failure;
                }
                ($this->onFailure)($failure);
            }
        });
    }

    /**
     * Sends everything queued now, in as few batches as the limits allow, and returns their ids in order. If sending
     * fails, the groups not yet sent stay queued.
     *
     * @return list<int>
     *
     * @throws ShimException when the shim refuses or cannot take a batch
     */
    public function flush(): array
    {
        if ($this->scheduled !== null) {
            EventLoop::cancel($this->scheduled);
            $this->scheduled = null;
        }

        $sent = [];
        while ($this->queue !== []) {
            // Take as many whole groups as fit.
            $commands = [];
            $origins = [];
            $bytes = self::ENVELOPE_BYTES - 1;
            $take = 0;
            foreach ($this->queue as $group) {
                $grownCommands = count($commands) + count($group['commands']);
                $grownBytes = $bytes + 1 + $group['bytes'];
                if ($take > 0 && ($grownCommands > $this->maxCommands || $grownBytes > $this->maxBytes)) {
                    break;
                }
                $origins[] = [count($commands), $group['origin']];
                array_push($commands, ...$group['commands']);
                $bytes = $grownBytes;
                ++$take;
            }

            $batch = $this->sink->send($commands);
            $this->queue = array_slice($this->queue, $take);
            $this->remember($batch, $commands, $origins);
            $sent[] = $batch;
        }

        return $sent;
    }

    /** How many commands are waiting to be sent. */
    public function pending(): int
    {
        return array_sum(array_map(static fn(array $group): int => count($group['commands']), $this->queue));
    }

    /**
     * The command an `error` event names by its `batch` and `index`, with the origin it was queued with; null when
     * the batch is not one this batcher sent, is settled, or was forgotten.
     */
    public function sent(int $batch, int $index): ?SentCommand
    {
        $entry = $this->ledger[$batch] ?? null;
        $command = $entry['commands'][$index] ?? null;
        if ($entry === null || $command === null) {
            return null;
        }

        $origin = '';
        foreach ($entry['origins'] as [$start, $name]) {
            if ($start > $index) {
                break;
            }
            $origin = $name;
        }

        return new SentCommand($batch, $index, $command, $origin);
    }

    /** Forgets a batch once its `batch.done` has been read: no `error` event about it can follow. */
    public function settled(int $batch): void
    {
        unset($this->ledger[$batch]);
    }

    /** How many sent batches are not settled yet (at most `remember`). */
    public function unsettled(): int
    {
        return count($this->ledger);
    }

    /**
     * @param list<array<string, mixed>> $commands
     * @param list<array{int, string}> $origins
     */
    private function remember(int $batch, array $commands, array $origins): void
    {
        $this->ledger[$batch] = ['commands' => $commands, 'origins' => $origins];
        while (count($this->ledger) > $this->remember && ($oldest = array_key_first($this->ledger)) !== null) {
            unset($this->ledger[$oldest]);
        }
    }

    private static function name(string $origin): string
    {
        return $origin === '' ? 'a group of commands' : $origin;
    }
}
