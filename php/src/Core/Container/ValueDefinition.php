<?php

declare(strict_types=1);

namespace Raphp\Core\Container;

/** A value taken as it is: for a closure that is the service itself, not its factory. */
final readonly class ValueDefinition implements Definition
{
    public function __construct(public mixed $value) {}

    public function resolve(Container $container, string $id): mixed
    {
        return $this->value;
    }
}
