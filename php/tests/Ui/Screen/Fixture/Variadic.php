<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Screen\Fixture;

/** Refused: a variadic parameter cannot be rebuilt by name. */
final readonly class Variadic
{
    /** @var list<int> */
    public array $items;

    public function __construct(int ...$items)
    {
        $this->items = array_values($items);
    }
}
