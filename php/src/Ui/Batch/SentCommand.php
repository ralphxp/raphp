<?php

declare(strict_types=1);

namespace Raphp\Ui\Batch;

/**
 * A command as it was sent: which batch, at which index, what it said, and who queued it. What an `error` event's
 * `batch` and `index` lead back to.
 */
final readonly class SentCommand
{
    /**
     * @param array<string, mixed> $command
     * @param string $origin what the batcher was told when the command was queued, such as "window 1 render"
     */
    public function __construct(
        public int $batch,
        public int $index,
        public array $command,
        public string $origin,
    ) {}
}
