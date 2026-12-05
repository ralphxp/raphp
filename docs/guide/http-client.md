# HTTP Client

`Raphp\Http\HttpClient` sends HTTP requests without blocking the event loop: HTTP/2 over `https://` when the
server offers it, HTTP/1.1 otherwise. It has its own `Request` and
`Response` classes (in `Raphp\Http\Client`), limits, connection reuse and one clear exception type.

## Making a request

```php
<?php

declare(strict_types=1);

use Raphp\Http\Client\Request;
use Raphp\Http\HttpClient;

require __DIR__ . '/../../vendor/autoload.php';

$client = new HttpClient();

$response = $client->request(new Request('http://127.0.0.1:8080/data'));
$data = json_decode($response->getBody()->buffer(), true, flags: JSON_THROW_ON_ERROR);
echo $response->getStatus(), ' ', $response->getHeader('content-type'), "\n";   // 200 application/json
```

- `Request` here is `Raphp\Http\Client\Request`, not the server's request class. In a file that has both, alias one:
  `use Raphp\Http\Client\Request as ClientRequest;`.
- The body is given as it is sent: it is not decoded (`content-encoding: gzip` stays gzip), and no
  `accept-encoding` is sent unless you set one.
- `request()` waits (without blocking other fibers) until the response headers arrive, then returns. The body is
  read afterwards.
- It works inside an HTTP handler, a worker, or the `Kernel::run()` closure. Create one client and reuse it: it keeps
  connections open and reuses them.

### Sending JSON

```php
$request = new Request('http://127.0.0.1:8080/items', 'POST', json_encode(['name' => 'lamp'], JSON_THROW_ON_ERROR));
$request->setHeader('content-type', 'application/json');

$response = $client->request($request);
echo $response->getStatus(), ' ', $response->getBody()->buffer(), "\n";   // 201 {"name":"lamp"}
```

The second argument is the method, the third the body. Set headers with `setHeader()` and `addHeader()`.

## Reading the response

- `getStatus()`, `getReason()`, `getHeader('name')`, `getHeaderArray('name')`.
- `getBody()->buffer()` reads the whole body into a string.
- For a large body, read it in chunks:

  ```php
  $response = $client->request(new Request('http://127.0.0.1:8080/huge'));
  $bytes = 0;
  while (null !== $chunk = $response->getBody()->read()) {
      $bytes += strlen($chunk);   // or write it to a file
  }
  ```

> **Note:** A 4xx or 5xx status is a normal response, not an exception. Always check `getStatus()`.

## Limits and timeouts

Pass a `Raphp\Http\ClientLimits` to set limits for every request the client sends:

```php
use Raphp\Http\ClientLimits;

$client = new HttpClient(new ClientLimits(responseBytes: 1024 * 1024, transferTimeout: 5.0));
```

| Limit | Default | What it does |
|---|---|---|
| `responseBytes` | 10 MiB | largest response body read; past it, reading the body fails |
| `headerBytes` | 32 KiB | largest response head |
| `connectTimeout` | 10 s | to connect and finish the TLS handshake; one attempt |
| `transferTimeout` | 60 s | the whole exchange after connecting, body included |
| `inactivityTimeout` | 15 s | the longest wait for the next bytes |
| `redirects` | 5 | how many redirects are followed (0 to 20) |
| `connectionsPerHost` | 8 | connections open at once to one host and port; more requests wait for one |

For different limits, make another client.

- A body over `responseBytes` fails while you read it, with `Raphp\Stream\StreamException` (`the response body
  size exceeded the limit of 1000 bytes ...`). It is never held whole.
- A timeout throws `HttpClientException` (`... no answer within the transfer timeout of 1 s`), whose previous
  exception is a `Raphp\Http\Client\TimeoutException`. Running past `transferTimeout` or `inactivityTimeout`
  while reading the body fails the read the same way.

### Cancelling one request

To give one request less time, pass a cancellation:

```php
use Raphp\Async\CancelledException;
use Raphp\Async\TimeoutCancellation;

try {
    $response = $client->request(new Request('http://127.0.0.1:8080/slow'), new TimeoutCancellation(0.5));
} catch (CancelledException) {
    // gave up after 0.5 s; the connection is released
}
```

## Redirects

`301`, `302` and `303` are followed with a `GET` and no body. `307` and `308` are followed only for a `GET`; for other
methods you get the redirect back. A redirect to another host does not carry your request's headers.

`$response->getRequest()->getUri()` is the URL that finally answered. With `redirects: 0`, every redirect comes back
as it is, with its `location` header:

```php
$noFollow = new HttpClient(new ClientLimits(redirects: 0));
$response = $noFollow->request(new Request('http://127.0.0.1:8080/old'));
echo $response->getStatus(), ' ', $response->getHeader('location'), "\n";   // 302 /data
```

More redirects than the limit throws `HttpClientException`.

## HTTP/2

Over `https://`, the client offers HTTP/2 and uses it when the server agrees; nothing in your code changes.
`$response->getProtocolVersion()` says which was used (`2` or `1.1`). With HTTP/2, requests to one server share one
connection and run at once, up to what the server allows:

```php
use function Raphp\Async\async;
use function Raphp\Async\await;

$responses = await(array_map(
    fn(int $id) => async(fn() => $client->request(new Request("https://api.example.org/items/{$id}"))),
    range(1, 20),
));   // 20 requests, one connection
```

A body you stop reading before its end ends only its own request; the connection goes on. Plain `http://` is always
HTTP/1.1.

## TLS trust

`https://` URLs are checked against the system's certificate authorities, and the certificate must name the host.
For a private CA or a self-signed certificate, give the client that certificate:

```php
use Raphp\Network\Tls;

$client = new HttpClient(tls: Tls::client('/etc/myapp/ca.pem'));
```

Without it, a self-signed server fails with `HttpClientException` (`... closed during TLS handshake: certificate
verify failed`). `Tls::client()` has no option to turn checking off. Making certificates is covered in
[networking](networking.md).

## Errors

When there is no response at all, `request()` throws `Raphp\Http\HttpClientException`. Its message starts with the
method and the URL, and the cause is the previous exception:

```php
use Raphp\Http\HttpClientException;

try {
    $client->request(new Request('http://127.0.0.1:1/'));
} catch (HttpClientException $error) {
    echo $error->getMessage(), "\n";   // GET "http://127.0.0.1:1/": cannot connect to "tcp://127.0.0.1:1": Connection refused
}
```

This covers a refused or broken connection, a timeout, an unreadable response and too many redirects. A connection
refusal is reported at once: there is one attempt, not several.

A failed request is sent again only once, on a new connection, and only when a kept-alive connection was closed
by the server before any answer came: then a `GET`, `HEAD`, `OPTIONS`, `PUT` or `DELETE` with a string body is
repeated, and any other request only if none of it had been written. So a `POST` the server may have seen is
never repeated behind your back.

## See also

- [Requests](requests.md) and [responses](responses.md) for the server side.
- [WebSockets](websockets.md#the-client-side) for `WebSocketConnector`.
- [`HttpClient`](../api/Http.md#httpclient), [`ClientLimits`](../api/Http.md#clientlimits) in the API reference.
