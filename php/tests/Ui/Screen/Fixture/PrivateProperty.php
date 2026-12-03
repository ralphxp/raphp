<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Screen\Fixture;

/** Refused: a private property cannot be read back by name. */
final readonly class PrivateProperty
{
    public function __construct(public int $count = 0, private int $hidden = 0) {}

    public function hidden(): int
    {
        return $this->hidden;
    }
}
