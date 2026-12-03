<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Screen\Fixture;

/** Refused: a subclass could change what update() builds. */
readonly class NotFinal
{
    public function __construct(public int $count = 0) {}
}
