<?php

declare(strict_types=1);

namespace Raphp\Examples\HelloGui;

/** What the screen shows: the folder, whether a scan runs, what it has counted, and a line of news. */
final readonly class FilesState
{
    public function __construct(
        public string $path = '',
        public bool $busy = false,
        public int $files = 0,
        public int $folders = 0,
        public int $bytes = 0,
        public string $current = '',
        public string $status = 'Choose a folder and press Scan.',
        public bool $failed = false,
        public ?int $workerPid = null,
    ) {}
}
