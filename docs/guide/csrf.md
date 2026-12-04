# CSRF Protection

Cross-site request forgery is another site making your visitor's browser send a form to your site. The browser adds
your cookies, so without protection the request acts as the logged-in visitor. `Raphp\Http\CsrfProtection` refuses
such requests.

## Turning it on

Add it after `Sessions`, and put `CsrfProtection::field($request)` in every form that posts. Save this as
`apps/notes/main.php`:

```php
<?php

declare(strict_types=1);

use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Core\Kernel;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Http\CsrfProtection;
use Raphp\Http\FormReader;
use Raphp\Http\HttpServer;
use Raphp\Http\Session;
use Raphp\Http\Sessions;

require __DIR__ . '/../../vendor/autoload.php';

$logger = (new LoggerFactory())->create(LogLevel::Warning);
$server = new HttpServer($logger);
$forms = new FormReader();
$server->addMiddleware(new Sessions());
$server->addMiddleware(new CsrfProtection(forms: $forms));

$server->route('GET', '/', static function (Request $request): Response {
    $list = '';
    foreach (Session::of($request)->get('notes', []) as $note) {
        $list .= '<li>' . htmlspecialchars($note) . '</li>';
    }
    $html = "<ul>{$list}</ul>\n"
        . '<form method="post" action="/notes">'
        . CsrfProtection::field($request)          // <input type="hidden" name="_csrf" value="...">
        . '<input name="note"> <button>Add</button></form>' . "\n";

    return new Response(200, ['content-type' => 'text/html; charset=utf-8'], $html);
});
$server->route('POST', '/notes', static function (Request $request) use ($forms): Response {
    $session = Session::of($request);
    $session->set('notes', [...$session->get('notes', []), (string) $forms->read($request)->value('note')]);

    return new Response(303, ['location' => '/']);
});
$server->expose('127.0.0.1:8080');

$kernel = new Kernel($logger);
$server->attach($kernel);
exit($kernel->run(static function (Kernel $kernel) use ($server): void {
    $server->start();
    $kernel->awaitStop();
}));
```

The page's form carries the token:

```html
<form method="post" action="/notes"><input type="hidden" name="_csrf" value="u-s7AYt0TtBe6tIDLMsSvgPMdeIgltVC6G1oUg_AlwIuS4Lj6x1BiuT9fKh6j4D21-j8eo2objsZFznEfyoHIA"><input name="note"> <button>Add</button></form>
```

Posting that form from the page works (303, and the note is added). Everything else is answered 403, as a run with
curl showed:

| Request | Answer |
|---|---|
| From another site, with the visitor's cookie | `CSRF check failed: the request comes from https://evil.example` |
| From another site, even with a valid token | `CSRF check failed: the request comes from https://evil.example` |
| No `Origin` header and no token | `CSRF check failed: no token (send it in the _csrf field or the X-CSRF-Token header)` |
| Another visitor's token | `CSRF check failed: the token does not match this session` |

## What is checked

`GET`, `HEAD`, `OPTIONS` and `TRACE` pass unchecked: never change anything in those handlers. Every other request
(`POST`, `PUT`, `PATCH`, `DELETE`, ...) must pass two checks.

1. **Where it comes from.** Browsers send an `Origin` header with such requests (or at least a `Referer`). It must be
   this site: the same scheme, host and port as the request. When neither header is there, as with some privacy
   settings, the token alone decides.
2. **The token.** Each session has a secret token. The request must carry it in the `_csrf` form field or the
   `X-CSRF-Token` header. A token from another session, or no token, is refused. The comparison takes the same time
   whatever the token, so timing gives nothing away.

A token can be used any number of times while the session lasts. Each call to `token()` or `field()` gives a
differently masked copy of the same secret. That way a compressed page never repeats the same bytes, which would
help an attacker guess the token (the BREACH attack). Every copy is valid.

The token lives in the session, so a visitor who gets a form also gets a session cookie. When the session ends (idle
too long, or `clear()` at logout), old forms stop working: the visitor reloads the page.

## Forms and the request body

To find the `_csrf` field, the middleware reads the form. A body can only be read once, so the form is kept on the
request, and your handler's `$forms->read($request)` returns the same `Form`. Pass your `FormReader` to the middleware
(`forms: $forms`) so that your limits and upload folder apply. The form is read before your handler runs, so a body
over a limit is refused (413, `the form is over 1048576 bytes`) before the token is even checked.

## Scripts and JSON

A script sends the token in a header. Put it in the page, for example in a meta tag:

```php
$meta = '<meta name="csrf-token" content="' . CsrfProtection::token($request) . '">';
```

```js
fetch('/notes', {
  method: 'POST',
  headers: {
    'content-type': 'application/json',
    'x-csrf-token': document.querySelector('meta[name="csrf-token"]').content,
  },
  body: JSON.stringify({note: 'milk'}),
});
```

When the header is there, the body is not read.

## Options

```php
new CsrfProtection(
    trustedOrigins: ['https://example.org'],   // other origins allowed to post
    forms: $forms,                             // the FormReader your handlers use
    exempt: static fn(Request $request): bool  // requests to let through unchecked
        => str_starts_with($request->getUri()->getPath(), '/api/') && $request->getHeader('cookie') === null,
);
```

- **Behind a proxy that ends TLS**, the server sees `http://` while the browser sends `Origin: https://...`. List the
  public origin in `trustedOrigins`. An origin is `scheme://host` or `scheme://host:port`, nothing more; anything else
  throws `InvalidArgumentException`.
- **An API for other programs** (not browsers) that uses no cookies cannot be forged this way. Exempt it by a rule of
  your own, as above: nothing is exempt by default.

> **Warning:** exempt only requests that carry no cookies or other browser credentials. An exempt route that reads
> the session can be forged.

## Limits

- It protects only what changes state through unsafe methods. A `GET` handler that deletes or buys something is not
  protected.
- `CsrfProtection::token()` and `field()` need the `Sessions` middleware; without it they throw `LogicException`.
- It does not stop a script running on your own pages (cross-site scripting); escape what you print with
  `htmlspecialchars()`, as the sample does.

## See also

- `examples/web-app`: a whole site with sign-up, login, forms with validation and CSRF, signed links, API tokens and traces
- [Sessions](sessions.md), [Cookies](cookies.md) (`SameSite=Lax` already stops most cross-site posts in current
  browsers; the token covers the rest)
- [Requests](requests.md#forms-and-uploads)
- [`CsrfProtection`](../api/Http.md#csrfprotection) in the API reference
