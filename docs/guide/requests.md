# Requests

A handler receives a `Raphp\Http\Server\Request`. This page shows how to read what the client sent, and what the
server refuses before your handler runs.

## Method, path and query

```php
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;

$server->route('GET', '/search', static function (Request $request): Response {
    $method = $request->getMethod();               // "GET"
    $path = $request->getUri()->getPath();         // "/search"
    $q = $request->getQueryParameter('q');         // "hi there", or null
    $tags = $request->getQueryParameterArray('tag'); // ["a", "b"]

    return new Response(body: "{$method} {$path} q={$q} tags=" . implode(',', $tags) . "\n");
});
```

For `/search?q=hi+there&tag=a&tag=b`, this answers `GET /search q=hi there tags=a,b`.

- Query values are decoded (`+` and `%20` become spaces). A missing parameter is `null`.
- `getQueryParameterArray()` returns every value of a repeated parameter.
- For PHP's `x[]=1` style, parse the raw query yourself: `parse_str($request->getUri()->getQuery(), $query)`. Note
  that `parse_str()` keeps only the last `tag`.
- [Route parameters](routing.md#route-parameters) are read with `Router::parameters($request)`.

## Headers

```php
$agent = $request->getHeader('user-agent');      // first value, or null
$accept = $request->getHeaderArray('accept');    // every value, as a list
$hasToken = $request->hasHeader('authorization');
```

Header names are not case-sensitive.

## The body

The body is a stream: it arrives while your handler runs. Read it all at once, or chunk by chunk.

### Reading the whole body

```php
$server->route('POST', '/echo', static fn(Request $request): Response => new Response(body: $request->getBody()->buffer()));
```

`buffer()` waits (without blocking other requests) until the whole body has arrived, and returns it as a string. It
is fine for small bodies such as JSON or forms.

### Reading a large body in chunks

```php
$server->route('POST', '/count', static function (Request $request): Response {
    $body = $request->getBody();
    $bytes = 0;
    while (null !== $chunk = $body->read()) {
        $bytes += strlen($chunk);   // or write the chunk to a file
    }

    return new Response(body: "{$bytes} bytes\n");
});
```

Only one chunk is in memory at a time. Use this for uploads you write to disk.

### JSON bodies

There is no JSON helper. Decode with `JSON_THROW_ON_ERROR`, and answer 400 when the body is not what you expect. From
`examples/http-server/src/Api.php`:

```php
try {
    $body = json_decode($request->getBody()->buffer(), true, 4, JSON_THROW_ON_ERROR);
} catch (JsonException) {
    return self::json(HttpStatus::BAD_REQUEST, ['error' => 'the body must be JSON: {"limit": N}']);
}
$limit = is_array($body) ? ($body['limit'] ?? null) : null;
if (!is_int($limit)) {
    return self::json(HttpStatus::BAD_REQUEST, ['error' => 'the body must be JSON: {"limit": N}']);
}
```

`self::json()` builds a JSON response; see [responses](responses.md#json-responses). Keep the depth argument small
(`4` here): it limits how deeply nested a body the client can make you decode. To check the fields of a JSON body,
give the decoded array to a [validator](validation.md).

## Forms and uploads

`Raphp\Http\FormReader` reads what an HTML form sends, `application/x-www-form-urlencoded` or `multipart/form-data`,
files included:

```php
use Raphp\Http\FormReader;

$forms = new FormReader(maxFileBytes: 2 * 1024 * 1024, uploadDirectory: __DIR__ . '/uploads');

$server->route('POST', '/signup', static function (Request $request) use ($forms): Response {
    $form = $forms->read($request);

    $name = $form->value('name');            // the first value, or null
    $languages = $form->values('languages'); // every value sent under that name
    $avatar = $form->file('avatar');         // an UploadedFile, or null
    if ($avatar !== null) {
        $avatar->moveTo(__DIR__ . '/uploads/avatar-' . bin2hex(random_bytes(8)));
    }
    // ...
});
```

Make one `FormReader` and use it for every request. To check the fields, pass `$form->toArray()` to a
[validator](validation.md). It reads names the way PHP's `$_POST` does: `languages[]` becomes a list and
`address[city]` a key of `address`.

### Uploaded files

A file is written to a temporary file in `uploadDirectory` as it arrives, a piece at a time, so an upload is never
held in memory. `UploadedFile` gives:

- `clientName()`: the file name the browser sent, with no folder part;
- `clientType()`: the type the browser claimed (`application/octet-stream` when none);
- `size()` in bytes, and `path()`, the temporary file, to read with `Filesystem::openRead()`;
- `moveTo($path)` to keep it.

The temporary file is deleted when the request is done, unless you moved it. A file input left empty is no file:
`file()` returns null.

> **Warning:** the name and type come from the client. Never build a path from `clientName()` (the sample above makes
> its own name), and check the content yourself when the type matters.

`moveTo()` is a rename: quick when the target is on the same filesystem as `uploadDirectory`. Across filesystems PHP
copies the file, which stops the event loop for a large file. The default `uploadDirectory` is the system's temporary
folder, which is often held in memory (`/tmp` is on many Linux systems), so set it to a folder on disk next to where
the files end up.

### Form limits

| Option | Default | What it limits |
|---|---|---|
| `maxBytes` | 16 MiB | the whole body |
| `maxTextBytes` | 1 MiB | all text fields together, names included (and the whole of an urlencoded body) |
| `maxFields` | 1000 | fields, files included |
| `maxFiles` | 10 | files |
| `maxFileBytes` | 8 MiB | each file |

`read()` raises the server's body limit (see [below](#a-larger-body-for-one-route)) to `maxBytes` for that request.
What it cannot read is refused with Amp's `HttpErrorException`, which the server answers with its status and reason:

- **415** when the body is not a form (`not a form: send application/x-www-form-urlencoded or multipart/form-data`);
- **400** when a multipart body is malformed (`malformed multipart form: it ends inside a part`);
- **413** as soon as a limit is passed (`the file "huge.jpg" is over 2097152 bytes`). The file written so far is
  deleted, and the rest of the body is not read.

## Size and time limits

Pass a `Raphp\Http\ServerLimits` to the server to set what a client can make it hold or wait for:

```php
use Raphp\Http\HttpServer;
use Raphp\Http\ServerLimits;

$server = new HttpServer($logger, new ServerLimits(bodyBytes: 64 * 1024));
```

| Limit | Default | What it does | What the client sees |
|---|---|---|---|
| `bodyBytes` | 1 MiB | largest request body | **413**, as soon as the body passes the limit; the connection is then closed |
| `headerBytes` | 32 KiB | largest request head (request line and headers) | **431** |
| `streamTimeout` | 15 s | how long reading a body or sending a response may stall | the connection is closed |
| `connectionTimeout` | 60 s | how long an idle kept-alive connection stays open | the connection is closed |
| `connections` | 1,000 | connections open at once, for the whole server | further connections wait to be accepted |
| `connectionsPerIp` | 10 | connections at once from one client address (127.x and ::1 are not limited) | further connections are closed at once, with a warning in the log |
| `concurrentRequests` | 1,000 | requests in handlers at once | further requests wait for a free place |
| `compression` | `true` | compress responses; see [responses](responses.md#compression) | |

Every number must be at least 1, or the constructor throws an `InvalidArgumentException`.

The 413 and 431 answers are written by Amp, as an HTML error page, in HTTP/1.0. Your handler and your middleware never
see those requests.

### A larger body for one route

To accept a larger body on one route only, raise the limit for that request before you read the body:

```php
$server->route('POST', '/upload', static function (Request $request): Response {
    $body = $request->getBody();
    $body->increaseSizeLimit(100 * 1024 * 1024);
    $bytes = 0;
    while (null !== $chunk = $body->read()) {
        $bytes += strlen($chunk);
    }

    return new Response(body: "{$bytes} bytes\n");
});
```

With `bodyBytes` at 64 KiB, a 100 KiB body was refused (413) on `/echo` and accepted on a route that raised its limit.

> **Warning:** `connectionsPerIp` counts connections from the address the server sees. Behind a reverse proxy that
> is not on the same machine, every client has the proxy's address, so the limit of 10 applies to all of them
> together. Raise it in that case.

> **Note:** `headerBytes` is checked while the head arrives in pieces. A head that arrives in one read can be a few
> KiB larger than the limit and still be accepted (with a 4 KiB limit, an 8,000-byte header was accepted and a
> 100,000-byte one refused). Treat it as a guard against very large heads, not an exact size.

## See also

- [Responses](responses.md), [handlers](handlers.md).
- [`ServerLimits`](../api/Http.md#serverlimits) in the API reference.
