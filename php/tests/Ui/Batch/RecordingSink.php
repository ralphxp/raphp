<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Batch;

use Raphp\Ui\Batch\CommandSink;
use Raphp\Ui\Ffi\ShimClosedException;

/** Records the batches it is given; can fail on its n-th batch like a closed shim. */
final class RecordingSink implements CommandSink
{
    /** @var list<list<array<string, mixed>>> */
    public array $batches = [];

    private int $calls = 0;

    public function __construct(private int $firstId = 1, public ?int $failOn = null) {}

    public function send(array $commands): int
    {
        ++$this->calls;
        if ($this->failOn !== null && $this->calls >= $this->failOn) {
            throw new ShimClosedException('the shim is closed');
        }
        $this->batches[] = $commands;

        return $this->firstId++;
    }
}
