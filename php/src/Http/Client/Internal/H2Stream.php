<?php

declare(strict_types=1);

namespace Raphp\Http\Client\Internal;

use Revolt\EventLoop\Suspension;

/**
 * One request on an HTTP/2 connection of the client: its windows, the answer as it arrives, and the fiber waiting
 * for it.
 *
 * @internal
 */
final class H2Stream
{
    /** `:status` and the fields of the final answer, once it has come. */
    public ?int $status = null;

    /** @var array<string, list<string>> */
    public array $headers = [];

    /** @var list<string> body pieces not read yet */
    public array $pieces = [];

    /** The server ended the stream (END_STREAM). */
    public bool $ended = false;

    /** Why the stream failed; set once. */
    public ?\Throwable $error = null;

    /** Body bytes received. */
    public int $received = 0;

    /** Bytes read by the caller that the server has not been given back yet. */
    public int $unacked = 0;

    /** @var Suspension<null>|null */
    public ?Suspension $waiter = null;

    public function __construct(
        public readonly int $id,
        public readonly bool $head,
        public int $sendWindow,
        public int $receiveWindow,
    ) {}

    /** Wakes the fiber waiting on it, if any. */
    public function wake(): void
    {
        $waiter = $this->waiter;
        $this->waiter = null;
        $waiter?->resume(null);
    }

    public function fail(\Throwable $error): void
    {
        $this->error ??= $error;
        $this->wake();
    }
}
