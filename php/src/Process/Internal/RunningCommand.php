<?php

declare(strict_types=1);

namespace Raphp\Process\Internal;

/**
 * One command in flight, as {@see \Raphp\Process\ProcessRunner} tracks it.
 *
 * @internal
 */
final class RunningCommand
{
    public bool $stopRequested = false;

    public function __construct(public readonly CommandProcess $process, public readonly int $pid) {}
}
