<?php

declare(strict_types=1);

namespace Raphp\Core\Container;

use Closure;

/**
 * Builds `$class` (or the id it is defined under) through its constructor, filling parameters from their types.
 *
 * @param class-string|string|null $class
 */
function autowire(?string $class = null): AutowireDefinition
{
    return new AutowireDefinition($class);
}

/**
 * Builds `$class` through its constructor with only the parameters given by name ({@see
 * AutowireDefinition::constructorParameter()}) and defaults.
 *
 * @param class-string|string|null $class
 */
function create(?string $class = null): AutowireDefinition
{
    return new AutowireDefinition($class, autowire: false);
}

/** Builds the service by calling `$factory`; its parameters are filled from their types. */
function factory(callable $factory): FactoryDefinition // @phpstan-ignore missingType.callable (any parameters, filled by name and type)
{
    return new FactoryDefinition(Closure::fromCallable($factory));
}

/** The container's entry `$id`. */
function get(string $id): Reference
{
    return new Reference($id);
}

/** `$value` itself, even a closure. */
function value(mixed $value): ValueDefinition
{
    return new ValueDefinition($value);
}
