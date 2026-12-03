<?php

declare(strict_types=1);

namespace Raphp\Ui\Batch;

use Raphp\Ui\Ffi\ShimException;

/**
 * Where batches of shim commands go: the shim itself ({@see \Raphp\Ui\Ffi\Shim}), or a stand-in in tests.
 */
interface CommandSink
{
    /**
     * Sends one batch, in the object form, and returns its id (the one its `error` and `batch.done` events carry).
     *
     * @param list<array<string, mixed>> $commands
     *
     * @throws ShimException when the batch could not be sent
     */
    public function send(array $commands): int;
}
