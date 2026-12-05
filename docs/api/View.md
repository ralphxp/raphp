# `Raphp\View`

Generated from the code; do not edit by hand ([index](README.md)).

## Html

`final readonly class Raphp\View\Html`

HTML that is safe to print as it is (plan P11.5): what `$raw()` marks, and what partials, sections and views give.
`$e()` prints it unchanged, so nothing is escaped twice.

### Html::__construct()

```php
public function __construct(public string $html)
```

### Html::__toString()

```php
public function __toString(): string
```

## ViewException

`final class Raphp\View\ViewException` extends `Raphp\Error\RaphpException`

A view that cannot be rendered (plan P11.5): it is not there, it does not compile (at start), or it threw. The
message names the view's file and line; the cause is the previous exception.

## Views

`final class Raphp\View\Views`

Plain PHP views (plan P11.5): the files of `resources/views/`, read and compiled once when the application starts,
so rendering reads no file while a request waits, and a view that does not compile stops the start.

```php
return new Response(body: $views->render('notes/list', ['notes' => $notes]));   // resources/views/notes/list.php
return $views->response('notes/list', ['notes' => $notes]);                      // the same, as text/html
```

A view is HTML with PHP in it, given its data as variables and these helpers:

- `<?= $e($text) ?>` prints text escaped for HTML (an element, or a quoted attribute). Print everything through it:
  what is already HTML (`Html`: `$raw()`, partials, sections) passes unchanged.
- `$raw($html)` marks HTML you trust as safe; `$url($link)` is for `href` and `src` (only relative links and http,
  https, mailto and tel); `$json($value)` is for `<script>` (and attributes).
- `$partial('notes/item', ['note' => $note])` renders another view, as `Html`.
- `$layout('layouts/app', ['title' => 'Notes'])` renders this view inside a layout, which prints it with
  `$yield('content')`. `$section('aside')` ... `$end()` fills a section the layout prints with `$yield('aside')`.

A view must not wait (no calls to workers, no I/O): it renders in one go, with output buffering.

### Views::load()

```php
public static function load(string $directory): Raphp\View\Views
```

Reads and compiles every `.php` file under `$directory`; a file's name, without `.php`, is its view's name
(`notes/list`).

- `@throws` ViewException when the folder is not there or a view does not compile

### Views::names()

```php
public function names(): array
```

- `@return` list<string> the views' names

### Views::has()

```php
public function has(string $name): bool
```

### Views::render()

```php
public function render(string $name, array $data = []): Raphp\View\Html
```

Renders a view, inside its layout if it asks for one.

- `@param` array<string, mixed> $data the view's variables, by name
- `@throws` ViewException when the view is not there, or it (or its layout, or a partial) fails
- `@throws` InvalidArgumentException when a name of `$data` is not a variable's, or is a helper's

### Views::response()

```php
public function response(string $name, array $data = [], int $status = \Raphp\Http\HttpStatus::OK): Raphp\Http\Server\Response
```

`self::render()` as a `text/html` response.

- `@param` array<string, mixed> $data
