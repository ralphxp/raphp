<?php

declare(strict_types=1);

namespace Raphp\Core\Container;

/** Another entry of the container, by id. */
final readonly class Reference implements Definition
{
    public function __construct(public string $target) {}

    public function resolve(Container $container, string $id): mixed
    {
        return $container->get($this->target);
    }
}
