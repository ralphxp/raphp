# `Raphp\Validation`

Generated from the code; do not edit by hand ([index](README.md)).

## Field

`final readonly class Raphp\Validation\Field`

What one field must be (plan P9.3): its type, then rules, chained. Every method returns a new `Field`.

```php
Field::string()->required()->trim()->length(max: 100)
Field::integer()->range(min: 1, max: 10)->default(1)
Field::list(Field::string()->oneOf(['red', 'green']))->length(max: 3)
Field::object(['city' => Field::string()->required()])
```

A value is **missing** when it is absent, null, or an empty string (what an empty form input sends). A missing
value fails `required()`, takes its `default()`, or is left out of the result; no other rule runs on it.

Form values are strings, so the types convert what is clearly meant: `"42"` is the integer 42 for `integer()`,
`"on"` is true for `boolean()`. Anything else of the wrong type fails.

### Field::string()

```php
public static function string(): Raphp\Validation\Field
```

Text: a string of valid UTF-8.

### Field::integer()

```php
public static function integer(): Raphp\Validation\Field
```

A whole number: an int, or a string of digits with an optional sign (`"-12"`).

### Field::number()

```php
public static function number(): Raphp\Validation\Field
```

A number, as a float: an int, a float, or a string such as `"3.5"` or `"1e3"`.

### Field::boolean()

```php
public static function boolean(): Raphp\Validation\Field
```

true or false; from a form, `1`/`true`/`on`/`yes` and `0`/`false`/`off`/`no` (in any case).

### Field::list()

```php
public static function list(Raphp\Validation\Field $items): Raphp\Validation\Field
```

A list (`tags[]` in a form, an array in JSON), each item checked by `$items`.

### Field::object()

```php
public static function object(array $fields): Raphp\Validation\Field
```

A group of named fields (`address[city]` in a form, an object in JSON). Keys not listed are dropped.

- `@param` array<string, Field> $fields

### Field::required()

```php
public function required(): Raphp\Validation\Field
```

Fails when the value is missing.

### Field::default()

```php
public function default(mixed $value): Raphp\Validation\Field
```

The value to use when it is missing (not checked against the rules).

### Field::trim()

```php
public function trim(): Raphp\Validation\Field
```

Strips white space from both ends of a string before anything else; a value of only spaces is then missing.

### Field::length()

```php
public function length(?int $min = NULL, ?int $max = NULL): Raphp\Validation\Field
```

Characters of a string, or items of a list.

- `@throws` InvalidArgumentException when the bounds are negative or crossed

### Field::range()

```php
public function range(int|float|null $min = NULL, int|float|null $max = NULL): Raphp\Validation\Field
```

The smallest and largest value of a number.

- `@throws` InvalidArgumentException when min is larger than max

### Field::pattern()

```php
public function pattern(string $regex): Raphp\Validation\Field
```

A regular expression the whole string must match (anchor it: `/\A[a-z]+\z/`).

- `@throws` InvalidArgumentException when it is not a valid expression

### Field::oneOf()

```php
public function oneOf(array $values): Raphp\Validation\Field
```

- `@param` list<mixed> $values the allowed values, compared strictly after conversion

### Field::email()

```php
public function email(): Raphp\Validation\Field
```

An e-mail address (as PHP's `FILTER_VALIDATE_EMAIL` reads one).

### Field::url()

```php
public function url(array $schemes = ['http', 'https']): Raphp\Validation\Field
```

- `@param` list<string> $schemes the schemes allowed (so `javascript:` is not a link)

### Field::check()

```php
public function check(Closure $check): Raphp\Validation\Field
```

A rule of your own: the closure gets the converted value and returns an error message, or null when it is fine.

- `@param` Closure(mixed): ?string $check

### Field::messages()

```php
public function messages(array $messages): Raphp\Validation\Field
```

Your own error messages, by rule: `required`, `type`, `length.min`, `length.max`, `range.min`, `range.max`,
`pattern`, `oneOf`, `email`, `url`. `{min}`, `{max}` and `{values}` are filled in.

- `@param` array<string, string> $messages

## ValidationResult

`final readonly class Raphp\Validation\ValidationResult`

What a `Validator` found (plan P9.3): the clean values, or every error by field.

### ValidationResult::valid()

```php
public function valid(): bool
```

### ValidationResult::values()

```php
public function values(): array
```

The values of the listed fields, converted to their types; empty when the input is not valid.

- `@return` array<string, mixed>

### ValidationResult::errors()

```php
public function errors(): array
```

Every error, by field path (`email`, `address.city`, `tags.2`; `''` for the input as a whole), each a list of
messages such as "is required". The messages do not name the field: show them next to it.

- `@return` array<string, list<string>>

### ValidationResult::error()

```php
public function error(string $path): ?string
```

The first error of a field, or null: handy when showing a form again.

### ValidationResult::response()

```php
public function response(): Raphp\Http\Server\Response
```

A `422 Unprocessable Content` response with the errors as JSON: `{"errors": {"email": ["is required"]}}`.

## Validator

`final readonly class Raphp\Validation\Validator`

Checks input against a set of `Field`s (plan P9.3) and reports every error at once. The input is an array: a
form's `toArray()`, or decoded JSON. Only the fields you list come out; anything else the client sent is dropped.

```php
$validator = new Validator([
    'name' => Field::string()->required()->trim()->length(max: 100),
    'email' => Field::string()->required()->email(),
    'age' => Field::integer()->range(min: 0, max: 150),
]);
$result = $validator->validate($form->toArray());
if (!$result->valid()) {
    return $result->response();   // 422 with every error, as JSON
}
$values = $result->values();      // ['name' => 'Ada', 'email' => '...', 'age' => 36]: converted, trimmed
```

### Validator::__construct()

```php
public function __construct(private array $fields)
```

- `@param` array<string, Field> $fields

### Validator::validate()

```php
public function validate(mixed $input): Raphp\Validation\ValidationResult
```

- `@param` mixed $input an array; anything else fails as a whole
