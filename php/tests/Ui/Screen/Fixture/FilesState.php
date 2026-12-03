<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Screen\Fixture;

/** A state as the guide will show it. */
final readonly class FilesState
{
    public function __construct(
        public string $path = '',
        public bool $busy = false,
        public float $progress = 0,
        public ?string $result = null,
    ) {
        if ($progress < 0 || $progress > 1) {
            throw new \InvalidArgumentException('progress must be from 0 to 1');
        }
    }
}
