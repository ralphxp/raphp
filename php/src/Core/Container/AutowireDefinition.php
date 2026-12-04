<?php

declare(strict_types=1);

namespace Raphp\Core\Container;

/**
 * Builds a class through its constructor. Each parameter not given by name takes its default; one without a default
 * is filled, with autowiring, from its type (a service of that class or interface), else null when it allows null.
 * Without autowiring, only parameters given by name, defaults and nulls are used.
 */
final readonly class AutowireDefinition implements Definition
{
    /**
     * @param class-string|string|null $class null: the id itself
     * @param array<string, mixed> $parameters values (or definitions) for constructor parameters, by name
     */
    public function __construct(
        public ?string $class = null,
        public bool $autowire = true,
        public array $parameters = [],
    ) {}

    /** The same, with `$name` given: a value, or a definition such as `get('id')`. */
    public function constructorParameter(string $name, mixed $value): self
    {
        return new self($this->class, $this->autowire, [...$this->parameters, $name => $value]);
    }

    public function resolve(Container $container, string $id): mixed
    {
        return $container->make($this->class ?? $id, $this->parameters, $this->autowire);
    }
}
