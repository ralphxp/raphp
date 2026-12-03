<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Fixture;

final readonly class CounterState
{
    public function __construct(public int $count = 0, public bool $broken = false) {}
}
