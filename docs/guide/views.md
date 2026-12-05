# Views

A view is a page written as HTML with PHP in it: no new template language. Raphp reads and compiles every view once,
when the application starts, so rendering a page reads no file while a request waits. A view that does not compile
stops the start, with its file and line.

Everything a view prints goes through `$e()`, which escapes it for HTML. Text from a user is never printed as HTML by
accident.

## Where views live

In an application made from the template, views are the `.php` files under `resources/views/`. A view's name is its
path without `.php`: `resources/views/notes/list.php` is `notes/list`.

The folder is a setting. `config/app.php` reads it from `APP_VIEWS`:

```php
'views' => $env('APP_VIEWS', 'resources/views'),   // relative to the application, or absolute
```

If the setting names a folder that is not there, the start stops with `... is not a folder of views`. If an
application has no `views` setting, Raphp uses `resources/views/` when that folder is there, and has no views when it
is not.

## Rendering a view

The container holds the views as `Raphp\View\Views`. A controller asks for them in its constructor:

```php
use Raphp\View\Views;

final readonly class NoteController
{
    public function __construct(private Views $views, private Notes $notes) {}

    public function index(Request $request): Response
    {
        return $this->views->response('notes/list', ['notes' => $this->notes->all()]);
    }
}
```

A routes file asks for them the same way: `static function (Routes $routes, Views $views): void`.

- `response($name, $data, $status = 200)` gives a `text/html` response.
- `render($name, $data)` gives the HTML as `Raphp\View\Html`, so you can put it in a response of your own. `(string)`
  turns it into text.
- `has($name)` and `names()` say which views there are.

The keys of `$data` become the view's variables. A key must be a PHP variable name. It may not be a helper's name
(`e`, `raw`, `url`, `json`, `partial`, `layout`, `section`, `end`, `yield`) or `this`, and it may not start with `__`.
A wrong key throws `InvalidArgumentException`. Asking for a view that is not there throws `ViewException`:
`there is no view notes/lst (.../resources/views/notes/lst.php)`.

## Writing a view

```php
<?php

/** The user's notes. */

use App\Note;

/** @var list<Note> $notes */
$layout('layouts/app', ['title' => 'Notes']);
?>
<h1>Notes</h1>
<?php if ($notes === []): ?>
    <p>No notes yet.</p>
<?php else: ?>
    <ul>
    <?php foreach ($notes as $note): ?>
        <li><a href="<?= $url($note->link) ?>"><?= $e($note->title) ?></a></li>
    <?php endforeach ?>
    </ul>
<?php endif ?>
```

A view may begin with `declare(strict_types=1);` and `use` lines. It has no `namespace`. The `@var` comments are only
there for your editor.

A view must not wait. It cannot call a worker, run a query or do other I/O: fetch the data in the controller and pass
it in.

## The helpers

| Helper | Use it for |
|---|---|
| `<?= $e($text) ?>` | Text in an element, or in a quoted attribute. Handles strings, numbers and `Stringable`; `null` and `false` print nothing. Anything else is an error. |
| `$raw($html)` | HTML you trust and want printed as it is. It returns `Html`, which `$e()` prints unchanged. |
| `<?= $url($link) ?>` | Links in `href` and `src`. Lets through relative links and `http`, `https`, `mailto` and `tel`. Any other scheme (`javascript:`, `data:`, ...) becomes `#`, and the link is escaped. |
| `<?= $json($value) ?>` | A value for JavaScript, inside `<script>` or in a quoted attribute. `<`, `>`, `&` and quotes are escaped. |
| `$partial($name, $data)` | Another view, rendered with its own data. It returns `Html`. |
| `$layout($name, $data)` | Renders this view inside a layout. |
| `$section($name)` ... `$end()` | Fills a section that the layout prints. |
| `$yield($name, $default)` | Prints a section, in a layout. `$yield('content')` is the view itself. |

Always quote attributes: `value="<?= $e($value) ?>"`. `$e()` escapes quotes, but an unquoted attribute ends at a
space.

`Html` stands for "already HTML". Partials, sections, `$raw()` and `render()` give it. `$e()` prints it unchanged, so
you can print everything through `$e()` and never escape twice. To print HTML made in PHP, such as
`CsrfProtection::field($request)`, pass it as `new Html(...)`.

## Layouts and sections

A view asks for its layout with `$layout()`. The layout prints the view where it calls `$yield('content')`:

```php
<?php // resources/views/layouts/app.php

/** @var string $title */
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title><?= $e($title) ?></title>
    <?= $yield('head') ?>
</head>
<body>
<?= $yield('content') ?>
</body>
</html>
```

The layout gets the view's data, plus the data given to `$layout()`. Here that is `title`.

A view fills other sections between `$section('head')` and `$end()`. A section the view does not fill prints
nothing, or the `$default` of `$yield()`, escaped. A layout may ask for a layout of its own. A section left open
(`$section()` with no `$end()`) is an error with the view's file.

## Partials

```php
<?= $partial('partials/input', ['name' => 'email', 'label' => 'E-mail address', 'error' => $errors['email'] ?? null]) ?>
```

A partial gets only the data you give it. In the partial, `$value ??= '';` gives a default to a variable that was not
passed.

## Mistakes

A view that does not compile stops the start:

```
Raphp\View\ViewException: /srv/shop/resources/views/notes/list.php:12: syntax error, unexpected token "endforeach"
```

An exception thrown while a view renders becomes a `ViewException` with the view's file and line:
`.../notes/list.php:7: Error: Call to undefined method App\Note::titel()`. The original exception is kept as the
previous one. Nothing the view printed before the error is sent. The error pages ([Error Handling](errors.md)) answer
instead.

The example `examples/web-app` draws all its pages with views: a layout with a menu, a partial for form fields, and
the CSRF field passed in as `Html`.
