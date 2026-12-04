# `Raphp\Core\Container`

Generated from the code; do not edit by hand ([index](README.md)).

## AutowireDefinition

`final readonly class Raphp\Core\Container\AutowireDefinition` implements `Raphp\Core\Container\Definition`

Builds a class through its constructor. Each parameter not given by name takes its default; one without a default
is filled, with autowiring, from its type (a service of that class or interface), else null when it allows null.
Without autowiring, only parameters given by name, defaults and nulls are used.

### AutowireDefinition::__construct()

```php
public function __construct(public ?string $class = NULL, public bool $autowire = true, public array $parameters = [])
```

- `@param` class-string|string|null $class null: the id itself
- `@param` array<string, mixed> $parameters values (or definitions) for constructor parameters, by name

### AutowireDefinition::constructorParameter()

```php
public function constructorParameter(string $name, mixed $value): Raphp\Core\Container\AutowireDefinition
```

The same, with `$name` given: a value, or a definition such as `get('id')`.

### AutowireDefinition::resolve()

```php
public function resolve(Raphp\Core\Container\Container $container, string $id): mixed
```

## Container

`final class Raphp\Core\Container\Container` implements `Psr\Container\ContainerInterface`

Raphp's PSR-11 container (plan P10.8, in place of PHP-DI): definitions by id, autowiring by constructor types, each
service built once and shared. A class's constructor is read once per process and kept.

Definitions: a `Definition` (`autowire()`, `create()`, `factory()`, `get()`, `value()` in this namespace), a
closure (a factory), or any other value (the service itself). `ContainerInterface` is the container.

A circular dependency is reported with its chain. A service still being built in one fiber (its constructor waits)
is waited for by another fiber that asks for it, so both get the same one.

### Container::__construct()

```php
public function __construct(array $definitions = [], private readonly bool $autowire = true)
```

- `@param` array<string, mixed> $definitions

### Container::has()

```php
public function has(string $id): bool
```

### Container::get()

```php
public function get(string $id): mixed
```

- `@throws` NotFoundException when nothing is defined under `$id` and it is not a class that can be autowired
- `@throws` ContainerException when the service cannot be built

### Container::make()

```php
public function make(string $class, array $parameters = [], bool $autowire = true): object
```

Builds a new `$class` (not shared), filling its constructor: `$parameters` by name, then defaults, then by
type when `$autowire`, then null when the type allows it.

- `@template` T of object
- `@param` class-string<T>|string $class
- `@param` array<string, mixed> $parameters values or definitions
- `@return` ($class is class-string<T> ? T : object)
- `@throws` ContainerException

### Container::call()

```php
public function call(Closure $function, array $parameters = []): mixed
```

Calls `$function`, filling its parameters like a constructor's.

- `@param` array<string, mixed> $parameters values or definitions
- `@throws` ContainerException

## ContainerException

`class Raphp\Core\Container\ContainerException` extends `RuntimeException` implements `Psr\Container\ContainerExceptionInterface`

A service could not be built: a parameter nothing can fill, a circular dependency, a class that cannot be made.

## ContainerFactory

`final class Raphp\Core\Container\ContainerFactory`

The composition root: builds the PSR-11 container (Raphp's own `Container` since P10.8; PHP-DI before, D24).

It is the only place that wires services. Everything else receives its dependencies
through its constructor (O9). There are no helpers and no static access to the container.

A constructor or factory may wait: another fiber asking for the same service meanwhile waits
for it and gets the same one (risk R24, closed in P10.8).

### ContainerFactory::create()

```php
public function create(Raphp\Core\Config\Config $config, array $overrides = []): Psr\Container\ContainerInterface
```

- `@param` array<string, mixed> $overrides service definitions keyed by service id (`autowire()`, `factory()`, `get()`, a closure or a value), that replace the defaults (used by tests and to swap an implementation)

## Definition

`interface Raphp\Core\Container\Definition`

How a container builds one service. Made by `autowire()`, `create()`, `factory()`, `get()` and
`value()`; a plain value in the definitions is taken as it is, and a closure as a factory.

## FactoryDefinition

`final readonly class Raphp\Core\Container\FactoryDefinition` implements `Raphp\Core\Container\Definition`

Calls a function to build the service. Its parameters are filled like a constructor's: by type (the container itself
for `ContainerInterface`), else default, else null.

### FactoryDefinition::__construct()

```php
public function __construct(public Closure $factory, public array $parameters = [])
```

- `@param` array<string, mixed> $parameters values (or definitions) for the function's parameters, by name

### FactoryDefinition::parameter()

```php
public function parameter(string $name, mixed $value): Raphp\Core\Container\FactoryDefinition
```

### FactoryDefinition::resolve()

```php
public function resolve(Raphp\Core\Container\Container $container, string $id): mixed
```

## NotFoundException

`final class Raphp\Core\Container\NotFoundException` extends `Raphp\Core\Container\ContainerException` implements `Psr\Container\NotFoundExceptionInterface`

No definition for the id asked for, and it is not a class that can be autowired.

## Reference

`final readonly class Raphp\Core\Container\Reference` implements `Raphp\Core\Container\Definition`

Another entry of the container, by id.

### Reference::__construct()

```php
public function __construct(public string $target)
```

### Reference::resolve()

```php
public function resolve(Raphp\Core\Container\Container $container, string $id): mixed
```

## ValueDefinition

`final readonly class Raphp\Core\Container\ValueDefinition` implements `Raphp\Core\Container\Definition`

A value taken as it is: for a closure that is the service itself, not its factory.

### ValueDefinition::__construct()

```php
public function __construct(public mixed $value)
```

### ValueDefinition::resolve()

```php
public function resolve(Raphp\Core\Container\Container $container, string $id): mixed
```
