# `Raphp\Ui\Screen`

Generated from the code; do not edit by hand ([index](README.md)).

## InvalidStateException

`final class Raphp\Ui\Screen\InvalidStateException` extends `Raphp\Error\RaphpException`

A screen's state class does not have the shape `ScreenState` needs, or a change names a property it does not have
or gives one a value of the wrong type.

## Screen

`interface Raphp\Ui\Screen\Screen`

One screen of an application: its starting state and how it looks for a given state (FRAMEWORK 8.2).

`build()` must be a pure function of the state: same state, same widgets. The framework calls it again after
every change of the state and sends the shim only the difference (P4.2). Handlers set on the widgets reach the
state through the `ScreenState` passed in, not through globals:

```php
new Button(label: 'Scan', onClick: fn () => $state->update(busy: true));
```

- `@template` T of object a `final readonly` class whose constructor promotes every property (see `ScreenState`)

### Screen::initialState()

```php
abstract public function initialState(): object
```

- `@return` T

### Screen::build()

```php
abstract public function build(Raphp\Ui\Screen\ScreenState $state): Raphp\Ui\Widget\Widget
```

- `@param` ScreenState<T> $state

## ScreenState

`final class Raphp\Ui\Screen\ScreenState`

Holds a screen's state, an immutable object, and replaces it when it changes.

The state is an application's own `final readonly` class whose constructor promotes every property:

```php
final readonly class FilesState
{
    public function __construct(public string $path = '', public bool $busy = false, public float $progress = 0) {}
}
```

`update(busy: true)` builds the next state **through that constructor**, with the current values and the named
changes, so PHP's types and the class's own checks apply to every change. A change that leaves every property
identical (`===`: scalars and arrays by value and type, objects inside the state by identity) is not a change: the
version stays and nobody is told. A value `update()` does not name is kept as it is, so it never counts; a new
object equal to the old one does count (a render more, which the diff turns into nothing). Loose `==` is not used:
it calls the strings `'10'` and `'1e1'` equal.

Each real change raises `version()` by one and calls `$onChange` with the old and the new state; the application
kernel (P4.5) uses it to schedule the next render.

- `@template` T of object

### ScreenState::__construct()

```php
public function __construct(object $initial, private readonly ?Closure $onChange = NULL)
```

- `@param` T $initial
- `@param` (Closure(T, T): void)|null $onChange called after each real change, with the old and the new state
- `@throws` InvalidStateException when the state's class does not have the required shape

### ScreenState::get()

```php
public function get(): object
```

- `@return` T

### ScreenState::version()

```php
public function version(): int
```

How many real changes there have been; 0 for the initial state.

### ScreenState::update()

```php
public function update(mixed ...$changes): void
```

Changes the named properties: `$state->update(busy: false, result: $found)`.

An exception the state class's own constructor throws (its own checks) passes through unchanged, and the state
stays as it was.

- `@throws` InvalidStateException when a change is not named, names an unknown property, or has the wrong type

### ScreenState::replace()

```php
public function replace(object $next): void
```

Replaces the whole state with another of the same class.

- `@param` T $next
- `@throws` InvalidStateException when `$next` is of another class
