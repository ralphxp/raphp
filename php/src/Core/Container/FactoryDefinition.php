<?php

declare(strict_types=1);

namespace Raphp\Core\Container;

use Closure;

/**
 * Calls a function to build the service. Its parameters are filled like a constructor's: by type (the container itself
 * for `ContainerInterface`), else default, else null.
 */
final readonly class FactoryDefinition implements Definition
{
    /** @param array<string, mixed> $parameters values (or definitions) for the function's parameters, by name */
    public function __construct(public Closure $factory, public array $parameters = []) {} // @phpstan-ignore missingType.callable (any parameters, filled by name and type)

    public function parameter(string $name, mixed $value): self
    {
        return new self($this->factory, [...$this->parameters, $name => $value]);
    }

    public function resolve(Container $container, string $id): mixed
    {
        return $container->call($this->factory, $this->parameters);
    }
}
