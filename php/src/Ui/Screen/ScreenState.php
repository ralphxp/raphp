<?php

declare(strict_types=1);

namespace Raphp\Ui\Screen;

use Closure;
use ReflectionClass;
use TypeError;

/**
 * Holds a screen's state, an immutable object, and replaces it when it changes.
 *
 * The state is an application's own `final readonly` class whose constructor promotes every property:
 *
 * ```php
 * final readonly class FilesState
 * {
 *     public function __construct(public string $path = '', public bool $busy = false, public float $progress = 0) {}
 * }
 * ```
 *
 * `update(busy: true)` builds the next state **through that constructor**, with the current values and the named
 * changes, so PHP's types and the class's own checks apply to every change. A change that leaves every property
 * identical (`===`: scalars and arrays by value and type, objects inside the state by identity) is not a change: the
 * version stays and nobody is told. A value `update()` does not name is kept as it is, so it never counts; a new
 * object equal to the old one does count (a render more, which the diff turns into nothing). Loose `==` is not used:
 * it calls the strings `'10'` and `'1e1'` equal.
 *
 * Each real change raises `version()` by one and calls `$onChange` with the old and the new state; the application
 * kernel (P4.5) uses it to schedule the next render.
 *
 * @template T of object
 */
final class ScreenState
{
    /** @var array<class-string, array<string, true>> the state classes already checked, with their constructor's parameter names */
    private static array $fields = [];

    /** @var T */
    private object $value;

    private int $version = 0;

    /**
     * @param T $initial
     * @param (Closure(T, T): void)|null $onChange called after each real change, with the old and the new state
     *
     * @throws InvalidStateException when the state's class does not have the required shape
     */
    public function __construct(object $initial, private readonly ?Closure $onChange = null)
    {
        self::checkClass($initial::class);
        $this->value = $initial;
    }

    /** @return T */
    public function get(): object
    {
        return $this->value;
    }

    /** How many real changes there have been; 0 for the initial state. */
    public function version(): int
    {
        return $this->version;
    }

    /**
     * Changes the named properties: `$state->update(busy: false, result: $found)`.
     *
     * An exception the state class's own constructor throws (its own checks) passes through unchanged, and the state
     * stays as it was.
     *
     * @throws InvalidStateException when a change is not named, names an unknown property, or has the wrong type
     */
    public function update(mixed ...$changes): void
    {
        $class = $this->value::class;
        $fields = self::$fields[$class] ?? [];
        foreach (array_keys($changes) as $name) {
            if (is_int($name)) {
                throw new InvalidStateException("{$class}: name each change, as in update(busy: true)");
            }
            if (!isset($fields[$name])) {
                throw new InvalidStateException("{$class} has no property \"{$name}\"");
            }
        }

        try {
            $next = new $class(...[...get_object_vars($this->value), ...$changes]);
        } catch (TypeError $error) {
            throw new InvalidStateException("{$class}: {$error->getMessage()}", previous: $error);
        }

        $this->replace($next);
    }

    /**
     * Replaces the whole state with another of the same class.
     *
     * @param T $next
     *
     * @throws InvalidStateException when `$next` is of another class
     */
    public function replace(object $next): void
    {
        if ($next::class !== $this->value::class) {
            throw new InvalidStateException('the state is a ' . $this->value::class . ', not a ' . $next::class);
        }
        if (get_object_vars($next) === get_object_vars($this->value)) {
            return;
        }

        $previous = $this->value;
        $this->value = $next;
        ++$this->version;
        if ($this->onChange !== null) {
            ($this->onChange)($previous, $next);
        }
    }

    /**
     * A state class must be `final readonly` (nobody can change a state in place, and `update()` cannot be fooled by
     * a subclass), and every constructor parameter and every property must be one and the same promoted public
     * property, so that the current values passed back by name rebuild the same state. (A readonly class cannot have
     * static properties, and PHP cannot promote a variadic parameter, so neither needs a check of its own.)
     *
     * @param class-string $class
     */
    private static function checkClass(string $class): void
    {
        if (isset(self::$fields[$class])) {
            return;
        }

        $reflection = new ReflectionClass($class);
        if (!$reflection->isFinal() || !$reflection->isReadOnly()) {
            throw new InvalidStateException("{$class}: a screen's state must be a final readonly class");
        }
        $fields = [];
        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
            if (!$parameter->isPromoted()) {
                throw new InvalidStateException("{$class}: constructor parameter \"{$parameter->getName()}\" must be a promoted property");
            }
            $fields[$parameter->getName()] = true;
        }
        foreach ($reflection->getProperties() as $property) {
            if (!$property->isPublic() || !$property->isPromoted()) {
                throw new InvalidStateException("{$class}: property \"{$property->getName()}\" must be public and set by the constructor");
            }
        }

        self::$fields[$class] = $fields;
    }
}
