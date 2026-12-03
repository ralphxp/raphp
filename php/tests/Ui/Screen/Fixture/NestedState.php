<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Screen\Fixture;

/** A state holding another object. */
final readonly class NestedState
{
    public function __construct(public OtherState $item, public int $count = 0) {}
}
