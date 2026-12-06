<?php

declare(strict_types=1);

namespace Raphp\Schedule;

use Closure;

/** A task of a {@see Schedule}: what runs, and when. */
final readonly class ScheduledTask
{
    /**
     * @param Closure(): mixed $task
     * @param bool $overlap whether a run starts while the one before is still running; by default it is skipped, with a warning
     */
    public function __construct(
        public string $name,
        public Cron $cron,
        public Closure $task,
        public bool $overlap = false,
    ) {}
}
