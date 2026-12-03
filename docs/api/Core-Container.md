# `Raphp\Core\Container`

Generated from the code; do not edit by hand ([index](README.md)).

## ContainerFactory

`final class Raphp\Core\Container\ContainerFactory`

The composition root: builds the PSR-11 container (PHP-DI 7, D24).

It is the only place that wires services. Everything else receives its dependencies
through its constructor (O9). There are no helpers and no static access to the container.

Services must be built without suspending the current Fiber. PHP-DI's circular-dependency
guard is kept per container, not per Fiber (verified with 7.1.1), so if a constructor or
factory suspends while a service is being built, a second Fiber asking for the same service
fails with a misleading "Circular dependency" error. Do asynchronous initialisation in a
separate step after the container is built (FRAMEWORK 4.9, risk R24).

### ContainerFactory::create()

```php
public function create(Raphp\Core\Config\Config $config, array $overrides = []): Psr\Container\ContainerInterface
```

- `@param` array<string, mixed> $overrides service definitions, in PHP-DI syntax and keyed by service id, that replace the defaults (used by tests and by later phases to swap an implementation)
