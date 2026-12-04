<?php

declare(strict_types=1);

namespace Raphp\Core\Container;

/**
 * How a container builds one service. Made by {@see autowire()}, {@see create()}, {@see factory()}, {@see get()} and
 * {@see value()}; a plain value in the definitions is taken as it is, and a closure as a factory.
 */
interface Definition
{
    /** @internal called by {@see Container} */
    public function resolve(Container $container, string $id): mixed;
}
