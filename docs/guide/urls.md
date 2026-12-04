# URLs

`Raphp\Http\Url` has three helpers for what is easy to get wrong by hand: resolving a link against a page, setting
query parameters with the right escaping, and getting a URL's origin.

## Resolving a link

```php
<?php

declare(strict_types=1);

use Raphp\Http\Url;

require __DIR__ . '/../../vendor/autoload.php';

echo Url::resolve('https://a.example/x/y', '../z?q'), "\n";                   // https://a.example/z?q
echo Url::resolve('https://a.example/x/y', 'https://b.example/A/./b'), "\n";  // https://b.example/A/b
```

[`Url::resolve()`](../api/Http.md#urlresolve) follows RFC 3986, as a browser does for a link on a page. An absolute reference is
returned normalized. Use it for redirects (`Location` headers) and links found in HTML.

## Setting query parameters

```php
echo Url::withQuery('https://a.example/search?q=old&page=2', ['q' => 'new words', 'page' => null]), "\n";
// https://a.example/search?q=new%20words

echo Url::withQuery('https://a.example/list?tag=a&tag=b&sort=x', ['tag' => 'c', 'n' => 10, 'on' => true]), "\n";
// https://a.example/list?sort=x&tag=c&n=10&on=1
```

- Each parameter you give replaces every parameter of that name already in the URL. The others stay.
- `null` removes the name.
- Values may be strings, integers, floats or booleans (`true` becomes `1`).
- Escaping follows RFC 3986: a space is `%20`, not `+`.

A replaced parameter moves to the end of the query, as `tag` did above.

## Getting the origin

```php
echo Url::origin('http://localhost:8080/app/index.html'), "\n";   // http://localhost:8080
echo Url::origin('https://Example.org:443/x'), "\n";              // https://example.org
var_dump(Url::origin('file:///etc/hosts'));                      // NULL
```

`origin()` gives the scheme, host and port as a browser sends them in an `Origin` header: lowercase host, default port
left out. Compare it with the header to check where a request comes from. A URL without an origin (`file:`, `data:`)
gives `null`. The [WebSocket](websockets.md) endpoint checks origins for you.

## Errors

An invalid URL throws `InvalidArgumentException`:

```
"http://[bad" is not a valid URL: its host and port are not valid
```

For anything more (changing the path, the user info, building a URL from parts) use `Raphp\Http\Uri`, a PSR-7 URI:
`Uri::parse('https://example.org/a?b')->withPath('/c')`, `->resolve('../d')`, `->getOrigin()`. The
[HTTP client](http-client.md) accepts its URLs.
