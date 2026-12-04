<?php

declare(strict_types=1);

namespace Raphp\Core\Container;

use Closure;
use Fiber;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;

/**
 * Raphp's PSR-11 container (plan P10.8, in place of PHP-DI): definitions by id, autowiring by constructor types, each
 * service built once and shared. A class's constructor is read once per process and kept.
 *
 * Definitions: a {@see Definition} (`autowire()`, `create()`, `factory()`, `get()`, `value()` in this namespace), a
 * closure (a factory), or any other value (the service itself). `ContainerInterface` is the container.
 *
 * A circular dependency is reported with its chain. A service still being built in one fiber (its constructor waits)
 * is waited for by another fiber that asks for it, so both get the same one.
 */
final class Container implements ContainerInterface
{
    /**
     * How each class's constructor is filled, read once per process.
     *
     * @var array<class-string, list<array{name: string, types: list<class-string>, optional: bool, nullable: bool}>|null>
     */
    private static array $plans = [];

    /** @var array<string, mixed> */
    private array $definitions;

    /** @var array<string, mixed> */
    private array $built = [];

    /** @var array<string, int> the fiber (its object id, 0 for the main one) building each id */
    private array $building = [];

    /** @var array<int, list<string>> each fiber's chain of ids being built */
    private array $chains = [];

    /** @var array<string, list<Suspension<mixed>>> fibers waiting for an id another fiber is building */
    private array $waiting = [];

    /** @param array<string, mixed> $definitions */
    public function __construct(array $definitions = [], private readonly bool $autowire = true)
    {
        $this->definitions = $definitions;
        $this->built[ContainerInterface::class] = $this;
        $this->built[self::class] = $this;
    }

    public function has(string $id): bool
    {
        if (array_key_exists($id, $this->built) || array_key_exists($id, $this->definitions)) {
            return true;
        }

        return $this->autowire && class_exists($id) && (new ReflectionClass($id))->isInstantiable();
    }

    /**
     * @throws NotFoundException when nothing is defined under `$id` and it is not a class that can be autowired
     * @throws ContainerException when the service cannot be built
     */
    public function get(string $id): mixed
    {
        if (array_key_exists($id, $this->built)) {
            return $this->built[$id];
        }
        $fiber = Fiber::getCurrent();
        $me = $fiber === null ? 0 : spl_object_id($fiber);
        if (isset($this->building[$id])) {
            if ($this->building[$id] === $me) {
                $chain = [...$this->chains[$this->building[$id]] ?? [], $id];

                throw new ContainerException('circular dependency: ' . implode(' -> ', array_slice($chain, (int) array_search($id, $chain, true))));
            }
            $suspension = EventLoop::getSuspension();
            $this->waiting[$id][] = $suspension;

            return $suspension->suspend();
        }
        if (!$this->has($id)) {
            throw new NotFoundException("nothing is defined as {$id}" . (($this->chains[$me] ?? []) !== [] ? ' (needed by ' . implode(' <- ', array_reverse($this->chains[$me])) . ')' : ''));
        }

        $this->building[$id] = $me;
        $this->chains[$me][] = $id;

        try {
            $service = array_key_exists($id, $this->definitions) ? $this->resolve($this->definitions[$id], $id) : $this->make($id, [], true);
        } catch (\Throwable $error) {
            $this->finish($id, $me);
            foreach ($this->waiting[$id] ?? [] as $waiter) {
                $waiter->throw($error);
            }
            unset($this->waiting[$id]);

            throw $error;
        }
        $this->finish($id, $me);
        $this->built[$id] = $service;
        foreach ($this->waiting[$id] ?? [] as $waiter) {
            $waiter->resume($service);
        }
        unset($this->waiting[$id]);

        return $service;
    }

    /**
     * Builds a new `$class` (not shared), filling its constructor: `$parameters` by name, then defaults, then by
     * type when `$autowire`, then null when the type allows it.
     *
     * @template T of object
     *
     * @param class-string<T>|string $class
     * @param array<string, mixed> $parameters values or definitions
     *
     * @return ($class is class-string<T> ? T : object)
     *
     * @throws ContainerException
     */
    public function make(string $class, array $parameters = [], bool $autowire = true): object
    {
        if (!array_key_exists($class, self::$plans)) {
            if (!class_exists($class)) {
                throw new NotFoundException("{$class} is not a class");
            }
            $reflection = new ReflectionClass($class);
            if (!$reflection->isInstantiable()) {
                throw new ContainerException("{$class} cannot be built: it is abstract, an interface or its constructor is not public");
            }
            $constructor = $reflection->getConstructor();
            self::$plans[$class] = $constructor === null ? null : self::plan($constructor);
        }
        $plan = self::$plans[$class];
        if ($plan === null) {
            return new $class();
        }

        return new $class(...$this->arguments($plan, $parameters, $autowire, "{$class}::__construct()"));
    }

    /**
     * Calls `$function`, filling its parameters like a constructor's.
     *
     * @param array<string, mixed> $parameters values or definitions
     *
     * @throws ContainerException
     */
    public function call(Closure $function, array $parameters = []): mixed // @phpstan-ignore missingType.callable (any parameters, filled by name and type)
    {
        $reflection = new ReflectionFunction($function);

        return $function(...$this->arguments(self::plan($reflection), $parameters, true, 'the factory at ' . $reflection->getFileName() . ':' . $reflection->getStartLine()));
    }

    private function resolve(mixed $definition, string $id): mixed
    {
        return match (true) {
            $definition instanceof Definition => $definition->resolve($this, $id),
            $definition instanceof Closure => $this->call($definition),
            default => $definition,
        };
    }

    /**
     * @param list<array{name: string, types: list<class-string>, optional: bool, nullable: bool}> $plan
     * @param array<string, mixed> $parameters
     *
     * @return array<string, mixed>
     */
    private function arguments(array $plan, array $parameters, bool $autowire, string $where): array
    {
        $arguments = [];
        foreach ($plan as $parameter) {
            $name = $parameter['name'];
            if (array_key_exists($name, $parameters)) {
                $arguments[$name] = $this->resolve($parameters[$name], $name);

                continue;
            }
            if ($parameter['optional']) {
                continue; // its default, as PHP-DI did
            }
            if ($autowire) {
                foreach ($parameter['types'] as $type) {
                    if ($this->has($type)) {
                        $arguments[$name] = $this->get($type);

                        continue 2;
                    }
                }
            }
            if ($parameter['nullable']) {
                $arguments[$name] = null;

                continue;
            }

            throw new ContainerException("cannot fill \${$name} of {$where}: " . ($parameter['types'] === [] ? 'give it by name' : 'nothing is defined as ' . implode(' or ', $parameter['types'])));
        }

        return $arguments;
    }

    /** @return list<array{name: string, types: list<class-string>, optional: bool, nullable: bool}> */
    private static function plan(ReflectionFunctionAbstract $function): array
    {
        return array_map(static function (ReflectionParameter $parameter): array {
            $type = $parameter->getType();
            $named = $type instanceof ReflectionUnionType ? $type->getTypes() : ($type === null ? [] : [$type]);
            $types = [];
            foreach ($named as $one) {
                if ($one instanceof ReflectionNamedType && !$one->isBuiltin()) {
                    /** @var class-string $class */
                    $class = $one->getName();
                    $types[] = $class;
                }
            }

            return [
                'name' => $parameter->getName(),
                'types' => $types,
                'optional' => $parameter->isOptional(),
                'nullable' => $type !== null && $type->allowsNull(),
            ];
        }, $function->getParameters());
    }

    private function finish(string $id, int $me): void
    {
        unset($this->building[$id]);
        array_pop($this->chains[$me]);
        if ($this->chains[$me] === []) {
            unset($this->chains[$me]);
        }
    }
}
