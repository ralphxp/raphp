<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Fixture;

final readonly class QueryState
{
    public function __construct(public string $query = '', public float $progress = 0) {}
}
