<?php

declare(strict_types=1);

namespace Raphp\Process\Internal;

/**
 * This process's id on every system (`posix_getpid()` is not on Windows).
 *
 * @internal
 */
final class Pid
{
    private function __construct() {}

    public static function current(): int
    {
        $pid = getmypid();

        return $pid === false ? throw new \LogicException('this process cannot tell its own id') : $pid;
    }
}
