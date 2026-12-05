# Responses

A handler returns a `Raphp\Http\Server\Response`: a status, headers and a body. This page shows the common kinds.

## Building a response

```php
use Raphp\Http\HttpStatus;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;

$server->route('GET', '/hello', static function (Request $request): Response {
    $response = new Response(HttpStatus::OK, ['content-type' => 'text/plain; charset=utf-8'], "hello\n");
    $response->setHeader('cache-control', 'no-store');
    $response->addHeader('x-tag', 'a');
    $response->addHeader('x-tag', 'b');   // a second value for the same header

    return $response;
});
```

- The constructor takes the status, an array of headers and the body; all are optional. `new Response()` is an empty
  200.
- `HttpStatus` has a constant for each status (`OK`, `CREATED`, `NO_CONTENT`, `NOT_FOUND`, ...). A plain int works too.
- Set `content-type` yourself; the server does not guess it.
- `setStatus()`, `setHeader()`, `addHeader()`, `removeHeader()` and `setBody()` change a response after it is built,
  for example in a [middleware](middleware.md).

## JSON responses

There is no JSON helper. Write a small function, as `examples/http-server/src/Api.php` does:

```php
/** @param array<string, mixed> $data */
private static function json(int $status, array $data): Response
{
    return new Response($status, ['content-type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
}
```

```php
return self::json(HttpStatus::CREATED, ['id' => 7, 'url' => '/items/7']);
```

## Redirects

Set the status and a `location` header:

```php
$server->route('GET', '/old', static fn(Request $request): Response => new Response(HttpStatus::MOVED_PERMANENTLY, ['location' => '/hello']));
```

Use `MOVED_PERMANENTLY` (301) or `PERMANENT_REDIRECT` (308) for a page that moved for good, `FOUND` (302) or
`SEE_OTHER` (303) after a form post, `TEMPORARY_REDIRECT` (307) to keep the method.

## Static files

There is no built-in static file server. For a few small files, read them once when the program starts and answer
from memory, as `examples/http-server/src/StaticFiles.php` does:

```php
/** For `/` (the index) and `/static/{name}`. */
public function serve(Request $request): Response
{
    $name = Router::parameters($request)['name'] ?? 'index.html';
    $file = $this->files[$name] ?? null;
    if ($file === null) {
        return new Response(HttpStatus::NOT_FOUND, ['content-type' => 'text/plain; charset=utf-8'], "Not found\n");
    }
    $headers = ['content-type' => $file['type'], 'etag' => $file['etag'], 'cache-control' => 'no-cache', 'x-content-type-options' => 'nosniff'];
    if ($request->getHeader('if-none-match') === $file['etag']) {
        return new Response(HttpStatus::NOT_MODIFIED, $headers);
    }

    return new Response(HttpStatus::OK, $headers, $file['body']);
}
```

`StaticFiles::load(__DIR__ . '/public')` reads every file of a known type in the folder, before the server starts.
The routes are:

```php
$files = StaticFiles::load(__DIR__ . '/public');
$server->route('GET', '/', $files->serve(...));
$server->route('GET', '/static/{name}', $files->serve(...));
```

This design is also safe: a name is looked up in a list of loaded files, so a request cannot reach any other file
(`/static/..%2F..%2Fetc%2Fpasswd` does not even match the route).

> **Warning:** If you build a path from a request (`$dir . '/' . $name`), check it. Never pass a raw parameter to a
> file function.

## Streaming a body

A body can be a stream instead of a string. The server sends it as it is produced, so you never hold it all in memory.

### A large file

Open it with the non-blocking filesystem (see [filesystem](filesystem.md)) and pass the stream:

```php
use Raphp\Filesystem\CooperativeFilesystem;
use Raphp\Filesystem\FileNotFoundException;

$files = new CooperativeFilesystem();
$server->route('GET', '/download', static function (Request $request) use ($files): Response {
    $path = __DIR__ . '/big.bin';
    try {
        $stat = $files->stat($path);
        $body = $files->openRead($path);
    } catch (FileNotFoundException) {
        return new Response(HttpStatus::NOT_FOUND);
    }

    return new Response(HttpStatus::OK, [
        'content-type' => 'application/octet-stream',
        'content-length' => (string) $stat->size,
    ], $body);
});
```

A 3 MB file downloaded this way arrived identical, with its `content-length`.

### Data produced over time

Return a generator as the body: each piece is sent as it is yielded, and the generator may wait in between:

```php
use Raphp\Stream\ReadableIterableStream;

use function Raphp\Async\delay;

$server->route('GET', '/ticks', static function (Request $request): Response {
    $ticks = (static function (): \Generator {
        for ($i = 1; $i <= 3; $i++) {
            yield "tick {$i}\n";
            delay(0.5);
        }
    })();

    return new Response(HttpStatus::OK, ['content-type' => 'text/plain'], new ReadableIterableStream($ticks));
});
```

`curl -N` prints the three lines half a second apart. For messages in both directions, use [WebSockets](websockets.md).

## Compression

Responses are compressed with gzip when all of these are true:

- the client sent `accept-encoding: gzip` (browsers and `curl --compressed` do);
- the `content-type` is text: `text/*`, `application/json`, JavaScript, or XML;
- the body is at least 860 bytes, or is a stream;
- the response has no `content-encoding` already and no `cache-control: no-transform`, and the request is not `HEAD`.

The server then adds `content-encoding: gzip` and `vary: accept-encoding`. A 13,200-byte text body was sent as 76
bytes. Images, archives and `application/octet-stream` are sent as they are. A streamed body is compressed piece by
piece, each piece sent as soon as it is made, so a live feed still arrives as it happens.

To turn it off for the whole server: `new ServerLimits(compression: false)`. Compressing streams yourself is in
[compression](compression.md).

## See also

- [Requests](requests.md), [error handling](errors.md).
- `Response` is Raphp's own (since P10.4), with the methods Amp's had: see [the API reference](../api/Http-Server.md).
