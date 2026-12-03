<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Screen\Fixture;

/** Refused: the parameter is not a property, so update() could not pass the current value back. */
final readonly class NotPromoted
{
    public int $count;

    public function __construct(int $start = 0)
    {
        $this->count = $start;
    }
}
