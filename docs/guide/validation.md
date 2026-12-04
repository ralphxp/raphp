# Validation

`Raphp\Validation\Validator` checks a form or a JSON body against the fields you describe. It reports every error at
once and gives back clean values, converted to their types.

## Checking a form

Save this as `apps/signup/main.php` (make the `apps/signup/uploads` folder first):

```php
<?php

declare(strict_types=1);

use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Core\Kernel;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Http\FormReader;
use Raphp\Http\HttpServer;
use Raphp\Validation\Field;
use Raphp\Validation\Validator;

require __DIR__ . '/../../vendor/autoload.php';

$logger = (new LoggerFactory())->create(LogLevel::Warning);
$server = new HttpServer($logger);

$forms = new FormReader(maxFileBytes: 2 * 1024 * 1024, uploadDirectory: __DIR__ . '/uploads');
$signup = new Validator([
    'name' => Field::string()->required()->trim()->length(max: 100),
    'email' => Field::string()->required()->email(),
    'age' => Field::integer()->range(min: 13),
    'languages' => Field::list(Field::string()->oneOf(['php', 'rust', 'go']))->length(max: 3),
    'newsletter' => Field::boolean()->default(false),
]);

$server->route('POST', '/signup', static function (Request $request) use ($forms, $signup): Response {
    $form = $forms->read($request);
    $result = $signup->validate($form->toArray());
    if (!$result->valid()) {
        return $result->response();
    }
    $avatar = $form->file('avatar');
    if ($avatar !== null) {
        $avatar->moveTo(__DIR__ . '/uploads/avatar-' . bin2hex(random_bytes(8)));
    }

    return new Response(200, ['content-type' => 'application/json'], json_encode([
        'welcome' => $result->values(),
        'avatar' => $avatar === null ? null : "{$avatar->clientName()}, {$avatar->size()} bytes",
    ]) . "\n");
});
$server->expose('127.0.0.1:8080');

$kernel = new Kernel($logger);
$server->attach($kernel);
exit($kernel->run(static function (Kernel $kernel) use ($server): void {
    $server->start();
    $kernel->awaitStop();
}));
```

A valid form:

```sh
curl -s http://127.0.0.1:8080/signup -d 'name=+Ada+' -d 'email=ada@example.org' -d 'age=36' \
     -d 'languages[]=php' -d 'languages[]=rust' -d 'newsletter=on'
```

```json
{"welcome":{"name":"Ada","email":"ada@example.org","age":36,"languages":["php","rust"],"newsletter":true},"avatar":null}
```

The name is trimmed, `"36"` became the integer 36, `on` became `true`. With a file
(`-F name=Ada -F email=ada@example.org -F avatar=@photo.jpg`), the answer ends with `"avatar":"photo.jpg, 300000 bytes"`.

A form with mistakes gets every error at once, with status 422:

```sh
curl -s http://127.0.0.1:8080/signup -d 'email=nope' -d 'age=9' -d 'languages[]=cobol' -d 'unknown=1'
```

```json
{"errors":{"name":["is required"],"email":["must be an e-mail address"],"age":["must be at least 13"],"languages.0":["must be one of 'php', 'rust', 'go'"]}}
```

Only the fields you list come out of `values()`. `unknown` was dropped, so a client cannot slip in a field you did
not ask for. Reading the form itself is covered in [Requests](requests.md#forms-and-uploads).

## Field types

Each field starts with its type. Form values are always strings, so the types convert what is clearly meant:

| Type | Accepts | Gives |
|---|---|---|
| `Field::string()` | text (valid UTF-8) | `string` |
| `Field::integer()` | an int, or digits with an optional sign: `"42"`, `"-7"` | `int` |
| `Field::number()` | an int, a float, or `"3.5"`, `"1e3"` | `float` |
| `Field::boolean()` | `true`/`false`, `1`/`0`, and `"true"`, `"on"`, `"yes"`, `"false"`, `"off"`, `"no"` (any case) | `bool` |
| `Field::list($item)` | a list (`tags[]` in a form, an array in JSON); each item is checked by `$item` | `list` |
| `Field::object([...])` | a group of named fields (`address[city]`, a JSON object) | `array` |

Anything else fails with "must be text", "must be a whole number", and so on. `" 12"`, `"1.5"` and `2.0` are not
integers; `"0x1A"` and `"NaN"` are not numbers.

## Missing values

A value is missing when it is absent, `null`, or an empty string, which is what an empty input sends. A missing
value:

- fails `required()` with "is required";
- takes its `default()`, used as it is without checking;
- or is left out of `values()`.

No other rule runs on a missing value, so an optional `email()` field may be left empty. An unchecked checkbox sends
nothing at all: give it `Field::boolean()->default(false)`.

Add `trim()` to strip spaces first; a value of only spaces is then missing.

## Rules

| Rule | Example | Error |
|---|---|---|
| `required()` | | is required |
| `length(min, max)` | `->length(max: 100)` | must be at most 100 characters long (items, for a list) |
| `range(min, max)` | `->range(min: 13)` | must be at least 13 |
| `pattern($regex)` | `->pattern('/\A[A-Z]{3}\z/')` | is not in the expected form |
| `oneOf($values)` | `->oneOf(['php', 'go'])` | must be one of 'php', 'go' |
| `email()` | | must be an e-mail address |
| `url($schemes)` | `->url()` (http and https), `->url(['https'])` | must be a link starting with http:// or https:// |
| `check($closure)` | see below | your message |

String lengths count characters, not bytes. `oneOf()` compares after conversion and strictly: `Field::integer()->oneOf([1, 2])`
accepts `"2"`. Anchor patterns with `\A` and `\z`, or they match part of the value. A rule that cannot work, such as a
length with `min` above `max` or a pattern that does not compile, throws `InvalidArgumentException` when you build it.

Every method returns a new `Field`, so a shared base is safe to extend:

```php
$name = Field::string()->trim()->length(max: 100);
$rules = ['first' => $name->required(), 'middle' => $name];
```

### Lists and groups

```php
new Validator([
    'tags' => Field::list(Field::string()->length(max: 20))->length(max: 5),
    'address' => Field::object([
        'city' => Field::string()->required(),
        'zip' => Field::integer(),
    ]),
]);
```

Errors inside are reported by path: `tags.1`, `address.city`. Missing items of a list are dropped.

### Your own rules

`check()` takes a closure that gets the converted value and returns an error message, or null when the value is fine:

```php
$even = Field::integer()->check(static fn(int $n): ?string => $n % 2 === 0 ? null : 'must be even');
```

It runs only on a value that passed the type and every other rule, items and fields of a list or group included.
Several `check()` calls run in order.

### Your own messages

```php
Field::string()->required()->length(min: 8)->messages([
    'required' => 'Choose a password',
    'length.min' => 'Use at least {min} characters',
]);
```

The rule names are `required`, `type`, `length.min`, `length.max`, `range.min`, `range.max`, `pattern`, `oneOf`,
`email` and `url`. `{min}`, `{max}` and `{values}` are filled in.

## The result

| Method | Gives |
|---|---|
| `valid()` | true when there is no error |
| `values()` | the clean values of the listed fields; empty when the input is not valid |
| `errors()` | every error, by field path: `['email' => ['is required']]` |
| `error('email')` | the first error of a field, or null: for showing a form again |
| `response()` | a 422 response with `{"errors": {...}}` as JSON |

The messages do not name the field ("is required"), so show them next to it. An HTML form handler re-renders the
form with `error()` for each field instead of returning `response()`.

## Validating JSON

The validator takes any array, so a JSON body works the same way:

```php
try {
    $input = json_decode($request->getBody()->buffer(), true, 8, JSON_THROW_ON_ERROR);
} catch (JsonException) {
    return new Response(400, body: "the body must be JSON\n");
}
$result = $validator->validate($input);
```

Input that is not an array at all (a JSON string or number) fails as a whole, under the path `''`.

## See also

- [Requests](requests.md#forms-and-uploads), for reading forms and files
- [`Validator`](../api/Validation.md#validator), [`Field`](../api/Validation.md#field) and
  [`ValidationResult`](../api/Validation.md#validationresult) in the API reference
