# HTTP: the server (plan P7.2) and the client (plan P7.3)

`Raphp\Http\HttpServer` on Raphp's own HTTP/1.1 core (plan P10.4) and HTTP/2 (plan P10.6: `h2` by ALPN over TLS, prior knowledge in the clear).

```php
$server = new HttpServer($logger, new ServerLimits(bodyBytes: 4 * 1024 * 1024));
$server->route('GET', '/files/{id}', static fn (Request $request): Response => new Response(body: Router::parameters($request)['id']));
$server->addMiddleware(new SomeAmpMiddleware());
$server->expose('127.0.0.1:8080');
$server->expose('0.0.0.0:8443', Tls::server('/etc/myapp/cert.pem', '/etc/myapp/key.pem'));   // HTTPS (P8.1)
$server->attach($kernel);   // stopped in order when the kernel shuts down
$server->start();
```

## Routes

Patterns are paths from `/` whose segments may be `{name}`; parameters are URL-decoded and read with `Router::parameters($request)`. A path no route has is **404**; a path with routes for other methods is **405** with an `Allow` header. `HEAD` is answered by the `GET` route when there is no `HEAD` route. A method must be upper case; the same route twice, a name used twice in a pattern, or a malformed pattern is refused when added.

## Middleware

`Raphp\Http\Server\Middleware`, the interface Amp's had (O13; no PSR-15 layer). Middleware runs in the order added, the first outermost. Innermost, around every handler, is the error boundary: a handler that throws is logged (`an HTTP handler failed`, with the method and path) and answered **500**, and the server carries on; an `HttpErrorException` keeps its status; a client's own error (a body over the limit) is answered with its status by the server core.

## Limits (`ServerLimits`)

| Limit | Default | When passed |
|---|---|---|
| `bodyBytes` | 1 MiB | **413**, as soon as the body read passes the limit: a client announcing 4 MiB and sending 64 KiB + 1 past a 64 KiB limit is answered at once; the connection is then closed |
| `headerBytes` | 32 KiB | 431 (414 for a request line that never ends); a head not complete within `streamTimeout`: 408 |
| `streamTimeout` | 15 s | a body or a response that stalls |
| `connectionTimeout` | 60 s | an idle keep-alive connection |
| `connections`, `connectionsPerIp`, `concurrentRequests` | 1,000, 10 (localhost not limited), 1,000 | a connection over the first two is closed at once; a request over the third waits its turn |
| `compression` | true | not applied by Raphp's core yet: responses are sent as they are until P10.11 |

The server's error answers (400, 408, 413, 414, 417, 431, 501, 505) close the connection. Request smuggling is refused, each case by a test (`php/tests/Http/Server/Http1/ParserTest.php`).

## Stopping

`stop()` closes the listeners, then waits for every request **whose handler is running** to be answered. A request that arrives, or has not reached its handler yet, while the server is stopping is answered **503** by Amp. Under the kernel (`attach`), the wait is bounded by the kernel's shutdown budget (5 s by default): a handler that never returns is abandoned and logged. Tested: a request in flight when `stop()` is called is answered 200; under the real kernel, Ctrl-C during a request answers it and the process exits 130.

# The HTTP client (PHP), plan P7.3

`Raphp\Http\HttpClient` over amphp/http-client. Amp-native like the server (O13): it takes Amp's `Request` and returns Amp's `Response`, whose body is a stream read as it arrives.

```php
$client = new HttpClient(new ClientLimits(responseBytes: 4 * 1024 * 1024));
$response = $client->request(new Request('https://example.org/data.json'), $cancellation);
$json = $response->getBody()->buffer();   // or read() it piece by piece
```

**TLS (P8.1, `tier3.md`):** `https://` verifies the server's certificate and name against the system's authorities, found where the distribution keeps them (F86), or against `new HttpClient(tls: Tls::client($caFile))` for a private CA or a self-signed certificate. Host names are resolved without blocking, even with no `resolv.conf` (F87).

## Limits (`ClientLimits`)

Set on every request the client sends, replacing the request's own; for other limits, make another client.

| Limit | Default | When passed |
|---|---|---|
| `responseBytes` | 10 MiB | reading the body fails with Amp's `StreamException` (previous: `ParseException`); the body is never held whole and the connection is closed. Measured at 64 KiB: 72 KiB held, 128 KiB of 16 MiB sent by the server |
| `headerBytes` | 32 KiB | `HttpClientException` |
| `connectTimeout` | 10 s | to connect (and for the TLS handshake); **one attempt** |
| `transferTimeout` | 60 s | the whole exchange after connecting, the body included |
| `inactivityTimeout` | 15 s | the longest wait for the next bytes |
| `redirects` | 5 (0 to 20) | 0 hands every redirect back as it is |
| `connectionsPerHost` | 8 | connections at once to one scheme, host and port; more requests wait for one |

## Behaviour

- **Connections are kept alive and reused**: 10 requests one after another use one connection; 200 at once with `connectionsPerHost: 4` use at most 4.
- **Errors:** a 4xx or 5xx is a response like any other. No response at all (refused, broken, timed out, unreadable headers, too many redirects) is one `HttpClientException` whose message starts with the method and the quoted URL; Amp's error is the previous exception.
- **Cancelling** through the `Cancellation` ends the request and gives its connection up (with one connection per host, the next request gets it at once); Amp's `CancelledException` is thrown as it is.
- **Redirects:** 301, 302 and 303 are followed with a `GET` and no body (Amp keeps the body: F80, corrected); 307 and 308 only for a `GET`, any other method gets the redirect back. A redirect to another host does not carry the request's headers.
- **Sent again** only when the request never reached the server (a kept-alive connection closed just before use), once. Amp's own retry, which repeats any failed `GET`, `HEAD`, `PUT` or `DELETE` (a timed-out one included), is off.
- **At most 3 connections made for one request.** Amp's pool would otherwise reconnect without end to a server that accepts and closes at once (F79).
