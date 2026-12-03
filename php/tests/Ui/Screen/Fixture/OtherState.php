<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Screen\Fixture;

/** A second state class, to check that replace() keeps to one class. */
final readonly class OtherState
{
    public function __construct(public string $path = '') {}
}
