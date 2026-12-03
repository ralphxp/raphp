<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Screen\Fixture;

/** Refused: the state could be changed in place, behind the framework's back. */
final class NotReadonly
{
    public function __construct(public int $count = 0) {}
}
