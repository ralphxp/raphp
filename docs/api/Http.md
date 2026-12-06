# `Raphp\Http`

Generated from the code; do not edit by hand ([index](README.md)).

## ClientLimits

`final readonly class Raphp\Http\ClientLimits`

The limits of an `HttpClient`, applied to every request it sends (a request's own settings are replaced). For
other limits, make another client. Sizes are bytes, times seconds.

- `responseBytes`: the most of a response body that is read; past it, reading the body fails (the rest is not read).
- `headerBytes`: the most of a response's headers (HTTP/1).
- `connectTimeout`: to open the connection, one attempt.
- `transferTimeout`: the whole exchange after connecting, the body included.
- `inactivityTimeout`: the longest wait for the next bytes of a response.
- `redirects`: how many redirects are followed; 0 hands every redirect back as it is.
- `connectionsPerHost`: connections open at once to one scheme, host and port; more requests wait for one.

### ClientLimits::__construct()

```php
public function __construct(
    public int $responseBytes = 10485760,
    public int $headerBytes = 32768,
    public float $connectTimeout = 10.0,
    public float $transferTimeout = 60.0,
    public float $inactivityTimeout = 15.0,
    public int $redirects = 5,
    public int $connectionsPerHost = 8,
)
```

## Cookies

`final readonly class Raphp\Http\Cookies`

Reading and setting cookies with safe defaults (plan P9.1): `HttpOnly`, `SameSite=Lax`, `Path=/`, and `Secure` when
the request came over TLS. Three kinds:

- **plain** (`self::get()`, `self::set()`): the value as you set it; anyone can read and change it;
- **signed** (`self::getSigned()`, `self::setSigned()`): readable by the browser, but a changed value, or
  one moved from another cookie, is refused;
- **sealed** (`self::getSealed()`, `self::setSealed()`): encrypted as well; the browser cannot read it.

A signed or sealed cookie carries its own expiry, checked here: a browser that keeps it longer gains nothing.

```php
$cookies = new Cookies([$key]);          // 32-byte keys: the first signs and seals, all are tried when reading
$cookies->setSealed($request, $response, 'cart', json_encode($cart), maxAge: 86400);
$cart = $cookies->getSealed($request, 'cart');   // null when missing, changed, expired, or from another key
```

To change keys, put the new one first and keep the old one after it until the cookies it made have expired.

Constants:

- `MAX_BYTES = 4096`: Browsers drop a cookie larger than this (name, value and attributes), silently.

### Cookies::__construct()

```php
public function __construct(
    array $keys = [],
    private ?bool $secure = NULL,
    private ?string $sameSite = 'Lax',
    private string $path = '/',
    private ?string $domain = NULL,
    ?Psr\Clock\ClockInterface $clock = NULL,
)
```

- `@param` list<string> $keys secret keys of `Crypto::KEY_BYTES` bytes (`Crypto::newKey()`); none is needed for plain cookies only
- `@param` bool|null $secure `Secure` on every cookie (true), never (false), or when the request came over TLS (null)
- `@param` string|null $sameSite `Lax` (the default), `Strict`, `None` (needs `Secure`), or null for no attribute
- `@param` string|null $domain the `Domain` attribute; null (the default) keeps the cookie to the exact host
- `@throws` InvalidArgumentException when a key or an option is not usable

### Cookies::get()

```php
public function get(Raphp\Http\Server\Request $request, string $name): ?string
```

A plain cookie's value, or null when the request has none.

### Cookies::set()

```php
public function set(
    Raphp\Http\Server\Request $request,
    Raphp\Http\Server\Response $response,
    string $name,
    string $value,
    ?int $maxAge = NULL,
): void
```

Sets a plain cookie on the response. The value may be any text (it is encoded).

- `@param` int|null $maxAge seconds the browser keeps it; null for a cookie that ends with the browser session
- `@throws` InvalidArgumentException when the name is not a valid cookie name or the cookie is too large

### Cookies::forget()

```php
public function forget(Raphp\Http\Server\Request $request, Raphp\Http\Server\Response $response, string $name): void
```

Tells the browser to delete the cookie (any kind): an empty value that has already expired.

### Cookies::getSigned()

```php
public function getSigned(Raphp\Http\Server\Request $request, string $name): ?string
```

A signed cookie's value, or null when it is missing, changed, made for another cookie name, signed with a key
that is not in the list, or expired.

### Cookies::setSigned()

```php
public function setSigned(
    Raphp\Http\Server\Request $request,
    Raphp\Http\Server\Response $response,
    string $name,
    string $value,
    ?int $maxAge = NULL,
): void
```

Sets a signed cookie: the browser can read the value, but not change it unnoticed.

- `@param` int|null $maxAge seconds it is valid, for the browser and checked here; null ends it with the browser session
- `@throws` InvalidArgumentException when there is no key, the name is not valid or the cookie is too large

### Cookies::getSealed()

```php
public function getSealed(Raphp\Http\Server\Request $request, string $name): ?string
```

A sealed cookie's value, or null when it is missing, changed, made for another cookie name, sealed with a key
that is not in the list, or expired.

### Cookies::setSealed()

```php
public function setSealed(
    Raphp\Http\Server\Request $request,
    Raphp\Http\Server\Response $response,
    string $name,
    string $value,
    ?int $maxAge = NULL,
): void
```

Sets a sealed cookie: encrypted and authenticated, so the browser can neither read nor change it.

- `@param` int|null $maxAge seconds it is valid, for the browser and checked here; null ends it with the browser session
- `@throws` InvalidArgumentException when there is no key, the name is not valid or the cookie is too large

## Cors

`final readonly class Raphp\Http\Cors` implements `Raphp\Http\Server\Middleware`

Cross-origin resource sharing (plan P11.6): which other sites' pages may read your answers in the browser, by the
rules of the Fetch standard.

```php
$routes->middleware(new Cors(
    origins: ['https://app.example.com'],
    methods: ['GET', 'POST', 'DELETE'],
    headers: ['content-type', 'authorization'],
    credentials: true,   // cookies and Authorization: the origin is named in the answer, never `*`
));
```

- A **preflight** (`OPTIONS` with `Origin` and `Access-Control-Request-Method`) is answered here, before routing:
  204 with what is allowed, kept by the browser for `$maxAge` seconds; 403 when the origin, the method or a header
  is not allowed. Your handlers never see it.
- Any other request with an allowed `Origin` gets `Access-Control-Allow-Origin` (and the other headers) on its
  answer. A request from an origin that is not allowed is still handled, without them, so the browser keeps the
  answer from the page. CORS decides what a page may read, not what may be sent: guard changes with
  `CsrfProtection` or tokens.
- `Vary: Origin` is added whenever the answer depends on the origin, so caches keep them apart.

Add it before the middleware that refuses requests (CSRF, rate limits): their refusals (`HttpErrorException`)
pass through it and get the CORS headers, so the page can read why.

### Cors::__construct()

```php
public function __construct(
    array $origins,
    array $methods = ['GET', 'HEAD', 'POST'],
    array $headers = [],
    private array $exposedHeaders = [],
    private bool $credentials = false,
    private int $maxAge = 600,
)
```

- `@param` list<string> $origins the origins allowed, `scheme://host[:port]`, or `['*']` for any
- `@param` list<string> $methods the methods allowed besides GET, HEAD and POST (which need no preflight); case matters, as in HTTP: `PATCH`, not `patch`
- `@param` list<string> $headers the request headers allowed besides the ones a browser always may send, or `['*']` for any
- `@param` list<string> $exposedHeaders response headers the page may read besides the simple ones (`x-request-id`, for example)
- `@param` bool $credentials whether cookies and `Authorization` go with the requests; not with any origin (`*`)
- `@param` int $maxAge how long a browser keeps a preflight's answer, in seconds (browsers cap it: 2 hours for Chromium); 0: not kept
- `@throws` InvalidArgumentException when an origin is not `scheme://host[:port]`, a method or header name is not a token, or credentials go with any origin

### Cors::handleRequest()

```php
public function handleRequest(Raphp\Http\Server\Request $request, Raphp\Http\Server\RequestHandler $requestHandler): Raphp\Http\Server\Response
```

## CsrfProtection

`final readonly class Raphp\Http\CsrfProtection` implements `Raphp\Http\Server\Middleware`

Protection against cross-site request forgery (plan P9.4): another site making a visitor's browser send a form to
yours, with the visitor's cookies. A middleware that lets safe requests (GET, HEAD, OPTIONS, TRACE) through and
checks every other one twice:

- the **origin**: the browser's `Origin` header (or else `Referer`) must be this site or one you trust;
- a **token** from the visitor's session, sent back in the `_csrf` form field or the `X-CSRF-Token` header.

A request that fails either check is answered 403. Add it after `Sessions` (the token lives in the session):

```php
$server->addMiddleware(new Sessions());
$server->addMiddleware(new CsrfProtection(forms: $forms));
// in a page with a form:
$html .= CsrfProtection::field($request);   // <input type="hidden" name="_csrf" value="...">
```

The token is masked afresh each time it is given out, so a compressed page does not reveal it (BREACH).

Constants:

- `FIELD = '_csrf'`: The form field that carries the token.
- `HEADER = 'x-csrf-token'`: The header that carries the token (for scripts).
- `KEY = '' . "\0" . 'raphp.csrf'`: Where the token's secret lives in the session; remove it to give the session a new token (done at login).

### CsrfProtection::__construct()

```php
public function __construct(
    array $trustedOrigins = [],
    ?Raphp\Http\FormReader $forms = NULL,
    private ?Closure $exempt = NULL,
)
```

- `@param` list<string> $trustedOrigins other origins allowed to send requests, such as `https://example.org` when a proxy in front ends TLS and the server itself sees `http`
- `@param` FormReader|null $forms the reader used when the token must be found in a form; pass the one your handlers use, so its limits and upload folder apply (the form is read once)
- `@param` (Closure(Request): bool)|null $exempt requests to let through unchecked, by your own rule (an API that no browser calls with cookies, for example); null: none
- `@throws` InvalidArgumentException when a trusted origin is not `scheme://host[:port]`

### CsrfProtection::token()

```php
public static function token(Raphp\Http\Server\Request $request): string
```

The token to put in a form or give to a script: the session's token, masked afresh. Starts a session (and its
cookie) when the visitor has none.

- `@throws` \LogicException when there is no `Sessions` middleware

### CsrfProtection::field()

```php
public static function field(Raphp\Http\Server\Request $request): string
```

A hidden form input carrying the token: `<input type="hidden" name="_csrf" value="...">`.

### CsrfProtection::handleRequest()

```php
public function handleRequest(Raphp\Http\Server\Request $request, Raphp\Http\Server\RequestHandler $requestHandler): Raphp\Http\Server\Response
```

## ErrorPages

`final readonly class Raphp\Http\ErrorPages`

An application's error answers (plan P11.4): what a client gets for an exception, an `HttpErrorException`, or a
path with no route. Given to `HttpServer::useErrorPages()`; an application run by `raphp` has them.

- **HTML or JSON, as the request asks.** A client whose `Accept` prefers `application/json` (or a `+json` type) to
  `text/html` gets `{"error": {"status": 500, "message": "Internal Server Error", "request_id": "..."}}`. Every
  other client gets an HTML page.
- **The application's own pages.** `{$directory}/404.php` for a 404, `500.php` for a 500, and so on, when the file is
  there; Raphp's plain page otherwise. A page is PHP that prints HTML, given `$status`, `$title` (the status's
  reason), `$message`, `$requestId`, `$details` (null unless debug) and `$e` (escapes a string for HTML).
- **Details only in debug.** With `$debug` true, the exception's class, message, file, line and trace are added
  (`details` in JSON). Never turn it on where clients you do not trust can reach the server.

### ErrorPages::__construct()

```php
public function __construct(
    private ?string $directory = NULL,
    private bool $debug = false,
    private ?Psr\Log\LoggerInterface $logger = NULL,
)
```

- `@param` string|null $directory the application's pages (`resources/errors`); null for Raphp's only
- `@param` bool $debug add the exception's details to the answer
- `@param` LoggerInterface|null $logger told when one of the application's pages fails (Raphp's page is sent instead)

### ErrorPages::render()

```php
public function render(
    Raphp\Http\Server\Request $request,
    int $status,
    ?string $message,
    ?Throwable $error,
    string $requestId,
    array $headers = [],
): Raphp\Http\Server\Response
```

The answer for an error status.

- `@param` string|null $message what the client is told (an `HttpErrorException`'s reason); the status's reason when null
- `@param` Throwable|null $error the exception, shown only in debug
- `@param` array<string, string> $headers headers to keep (a 405's `allow`)

### ErrorPages::wantsJson()

```php
public static function wantsJson(string $accept): bool
```

Whether an `Accept` header prefers JSON to HTML (by quality, then by order).

## Form

`final readonly class Raphp\Http\Form`

A form a browser sent (plan P9.3), read by `FormReader`: its text fields and its files, by field name. A name
may come more than once (`tags=a&tags=b`, or a `<select multiple>`), so each name holds a list.

### Form::value()

```php
public function value(string $name): ?string
```

The first value sent under `$name`, or null.

### Form::values()

```php
public function values(string $name): array
```

- `@return` list<string> every value sent under `$name`, in order

### Form::has()

```php
public function has(string $name): bool
```

### Form::file()

```php
public function file(string $name): ?Raphp\Http\UploadedFile
```

The first file sent under `$name`, or null (also when the visitor chose none).

### Form::files()

```php
public function files(string $name): array
```

- `@return` list<UploadedFile> every file sent under `$name` (`<input type="file" multiple>`)

### Form::fields()

```php
public function fields(): array
```

- `@return` array<string, list<string>> every text field, by name, as sent

### Form::toArray()

```php
public function toArray(): array
```

The text fields as nested arrays, the way PHP's `$_POST` reads names: `name` is a value (the last one sent),
`tags[]` adds to a list, `address[city]` is a key of `address`. Ready for a `Validator`. Files are not in it.

- `@return` array<array-key, mixed>

## FormReader

`final readonly class Raphp\Http\FormReader`

Reads a form from a request (plan P9.3): `application/x-www-form-urlencoded` and `multipart/form-data`, with files.
The body is read as it arrives; a file goes to a temporary file chunk by chunk, so an upload is never held in memory
and one over its limit is refused as soon as it passes it.

```php
$form = (new FormReader())->read($request);
$title = $form->value('title');
$photo = $form->file('photo');           // an UploadedFile, or null
```

What cannot be read is refused with an `HttpErrorException`, which the server answers with its status: 415 for a body
that is not a form, 400 for a malformed one, 413 when a limit is passed. Raphp's own parser: Amp's form parser
refuses a form with an empty file input (what browsers send when no file is chosen) and misreads a field without `=`.

### FormReader::__construct()

```php
public function __construct(
    private int $maxBytes = 16777216,
    private int $maxTextBytes = 1048576,
    private int $maxFields = 1000,
    private int $maxFiles = 10,
    private int $maxFileBytes = 8388608,
    private ?string $uploadDirectory = NULL,
)
```

- `@param` int $maxBytes the largest body, everything included
- `@param` int $maxTextBytes the most bytes of text fields together (names and values); also the largest urlencoded body
- `@param` int $maxFields the most fields, files included
- `@param` int $maxFiles the most files
- `@param` int $maxFileBytes the largest file
- `@param` string|null $uploadDirectory where files are written while the request is handled; null for the system's temporary folder (which may be in memory: `/tmp` often is)
- `@throws` InvalidArgumentException when a limit is below 1 (0 for `$maxFiles`) or the folder is not writable

### FormReader::read()

```php
public function read(Raphp\Http\Server\Request $request, ?Raphp\Async\Cancellation $cancellation = NULL): Raphp\Http\Form
```

A request's body can be read once: the form is kept on the request, and a second `read()` (yours, after the
`CsrfProtection` middleware read it for its token) returns the same `Form`.

- `@throws` HttpErrorException 415, 400 or 413, as above

## Health

`final readonly class Raphp\Http\Health`

Health checks (plan P11.7) for a load balancer or an orchestrator:

- **live** (`/health`): 200 while the server answers at all; when it stops answering, restart it.
- **ready** (`/health/ready`): 200 once every pool of workers has a member ready, 503 until then (or while a pool
  has none, after crashes); send it traffic only when ready. The answer says how many members of each pool are ready.

An application run by `raphp` turns them on with `withHealth()`.

### Health::__construct()

```php
public function __construct(private ?Closure $workerStates = NULL)
```

- `@param` (Closure(): array<string, array<string, WorkerState>>)|null $workerStates the workers' states, as `$supervisor->states(...)`

### Health::live()

```php
public function live(Raphp\Http\Server\Request $request): Raphp\Http\Server\Response
```

### Health::ready()

```php
public function ready(Raphp\Http\Server\Request $request): Raphp\Http\Server\Response
```

## HttpClient

`final class Raphp\Http\HttpClient`

An HTTP client on Raphp's own code (plan P10.9; over amphp/http-client before, with the same names): it takes a
`Request` and gives a `Response` once its headers have arrived, the body read as it comes. What it adds:
the limits of `ClientLimits` on every request, a pool of kept-alive connections per host, one exception that
names the request, and no repeats of a request that may have reached the server.

- An error status (4xx, 5xx) is a response like any other.
- Redirects 301, 302 and 303 are followed with a GET and no body (HEAD stays HEAD); 307 and 308 only for a GET or
  HEAD (any other method gets the redirect back). A redirect to another scheme, host or port does not carry the
  request's headers. More redirects than the limit: `HttpClientException`.
- A body over `responseBytes` fails while it is read (a `StreamException`, its previous a `ParseException`): it is
  never held whole, and the connection is closed.
- Cancelling a request ends it and closes its connection; the `CancelledException` is thrown as it is. A timeout is
  an `HttpClientException` whose previous is a `TimeoutException`.
- One connection is made per attempt, one attempt at the address. A request is sent a second time only when a
  kept-alive connection from the pool ended before any answer (the server had closed it), and then only if it is a
  GET, HEAD, OPTIONS, PUT or DELETE with a string body, or its sending failed.
- HTTPS verifies the server's certificate and name: against the system's authorities by default (F86), or against
  `$tls` (from `Tls::client()`, a private CA or a self-signed certificate). Over HTTPS, HTTP/2 is used when the
  server offers it (ALPN): one connection then carries many requests at once. Plain `http://` is HTTP/1.1.

Its connections never reach a worker: the spawner marks every descriptor close-on-exec before starting one (D51).

### HttpClient::__construct()

```php
public function __construct(
    private readonly Raphp\Http\ClientLimits $limits = new \Raphp\Http\ClientLimits(),
    ?Raphp\Socket\ClientTlsContext $tls = NULL,
    Raphp\Network\Network $network = new \Raphp\Network\SocketNetwork(),
)
```

### HttpClient::request()

```php
public function request(Raphp\Http\Client\Request $request, ?Raphp\Async\Cancellation $cancellation = NULL): Raphp\Http\Client\Response
```

Sends a request and returns once its headers have arrived; the body is read from the response.

- `@throws` HttpClientException
- `@throws` CancelledException when `$cancellation` comes first

## HttpClientException

`final class Raphp\Http\HttpClientException` extends `Raphp\Error\RaphpException`

A request sent by `HttpClient` got no response: the connection failed or broke, a timeout passed, the response
could not be read, or there were too many redirects. The message names the method and the URL; Amp's error is the
previous exception. A response with an error status (4xx, 5xx) is a response, not this exception.

## HttpProcess

`final class Raphp\Http\HttpProcess`

The side of an HTTP process started by `HttpProcesses` (plan P10.5): it listens where the master says, serves
until the master ends it, then stops accepting and finishes its requests.

```php
if (HttpProcess::isOne()) {
    $server = new HttpServer($logger);   // the same routes as ever
    exit(HttpProcess::run($server, WorkerArguments::parse($argv), $logger, function (MasterCalls $master) {
        // keep $master for the routes that call the compute pools
    }));
}
```

### HttpProcess::isOne()

```php
public static function isOne(): bool
```

Whether this process was started as an HTTP process.

### HttpProcess::run()

```php
public static function run(
    Raphp\Http\HttpServer $server,
    Raphp\Worker\WorkerArguments $arguments,
    Psr\Log\LoggerInterface $logger,
    ?Closure $onMaster = NULL,
    ?Raphp\Socket\ServerTlsContext $tls = NULL,
): int
```

Serves until the master ends this process; returns the exit code.

- `@param` ?Closure(MasterCalls): void $onMaster given the way to call the master's compute pools, once connected

## HttpProcesses

`final class Raphp\Http\HttpProcesses`

Several HTTP server processes on one port (plan P10.5, D96), started by the master like workers: each is this
program again, run as an `HttpProcess`, serving the same routes.

- **Sharing the port:** with `SO_REUSEPORT` on Linux, where the system spreads the connections; elsewhere the master
  listens once and every process accepts from that listener, inherited on descriptor 4 (macOS does not spread with
  `SO_REUSEPORT`).
- **A crashed process is replaced** by its generation's supervisor, with the restart policy given.
- **`reload()`** starts a new generation, waits until all of it listens, then stops the old one: it stops accepting
  and finishes the requests it has. No request is dropped.
- **The compute workers stay the master's:** a process's call to a pool goes through the master
  (`MasterCalls`); there is one set of them.
- **What is per process:** in-memory sessions (use a storage that the processes share, or keep a client on one
  process), WebSocket connections, counters.

Constants:

- `RELAY = 'raphp.http.relay'`: The method the master answers to relay a process's call to a compute pool.
- `ENV = 'RAPHP_HTTP_LISTEN'`: Tells a process where to listen: `fd:4` (an inherited listener) or the address to share by `SO_REUSEPORT`.

### HttpProcesses::__construct()

```php
public function __construct(
    private readonly Raphp\Process\ProcessSpawner $spawner,
    private readonly Psr\Log\LoggerInterface $logger,
    private readonly array $command,
    private readonly string $address,
    private readonly int $processes,
    private readonly ?Raphp\Supervisor\Supervisor $workers = NULL,
    private readonly ?bool $reusePort = NULL,
    private readonly Raphp\Supervisor\RestartPolicy $restart = new \Raphp\Supervisor\RestartPolicy(initialDelay: 0.2),
    private readonly float $grace = 5.0,
    private readonly Raphp\Network\Network $network = new \Raphp\Network\SocketNetwork(),
)
```

- `@param` list<string> $command the program to run as an HTTP process (`SelfCommand` gives this one)
- `@param` string $address `tcp://host:port` (a port of 0 takes a free one)
- `@param` ?Supervisor $workers the compute pools the processes may call through the master
- `@param` ?bool $reusePort true: share by `SO_REUSEPORT` (Linux only: elsewhere the system gives every connection to one listener); false: by an inherited listener; null: the first on Linux
- `@throws` \InvalidArgumentException for a count out of range, an address that is not TCP, or `SO_REUSEPORT` off Linux

### HttpProcesses::start()

```php
public function start(): void
```

Starts the first generation; returns once every process listens.

### HttpProcesses::reload()

```php
public function reload(): void
```

Replaces every process: the new ones first, then the old ones stop, finishing their requests.

### HttpProcesses::stop()

```php
public function stop(): void
```

### HttpProcesses::address()

```php
public function address(): string
```

The address the processes serve (with the port chosen for `:0`).

### HttpProcesses::pids()

```php
public function pids(): array
```

- `@return` list<int> the pids of the processes of the current generation

## HttpServer

`final class Raphp\Http\HttpServer`

An HTTP server for a Raphp application (plan P7.2, `docs/protocol/http.md`), on Raphp's own HTTP/1.1 core since P10.4
and HTTP/2 since P10.6 (`Server`: `h2` by ALPN over TLS, prior knowledge in the clear).

```php
$server = new HttpServer($logger);
$server->route('GET', '/files/{id}', static fn (Request $request) => new Response(body: Router::parameters($request)['id']));
$server->expose('127.0.0.1:8080');
$server->attach($kernel);   // stopped in order at shutdown
$server->start();
```

Middleware (`Raphp\Http\Server\Middleware`, the interface Amp's had, O13) runs in the order added, the first outermost. Every
handler sits inside an error boundary: one that throws is logged and answered 500, and the server carries on.
Stopping stops accepting, then lets the requests in flight finish; the kernel's shutdown budget bounds that wait.

### HttpServer::__construct()

```php
public function __construct(
    private readonly Psr\Log\LoggerInterface $logger,
    private readonly Raphp\Http\ServerLimits $limits = new \Raphp\Http\ServerLimits(),
)
```

### HttpServer::route()

```php
public function route(
    string $method,
    string $pattern,
    Raphp\Http\Server\RequestHandler|Closure $handler,
    ?string $name = NULL,
): void
```

Adds a route. The handler is a `RequestHandler` or a closure taking the request and returning the response.

- `@param` RequestHandler|Closure(Request): Response $handler
- `@param` string|null $name a name to build the route's URL by, with `self::urls()`
- `@throws` \InvalidArgumentException when the method, pattern or name is not valid, or the route or name exists

### HttpServer::urls()

```php
public function urls(?string $base = NULL, ?Raphp\Http\UrlSigner $signer = NULL): Raphp\Http\UrlGenerator
```

Builds URLs of this server's named routes (plan P9.5). Routes added later are known too.

- `@param` string|null $base the public address, such as `https://example.org` (or `https://example.org/app` behind a proxy that serves it under a prefix), for absolute URLs; null for paths only
- `@param` UrlSigner|null $signer to make signed URLs
- `@throws` \InvalidArgumentException when the base is not an http or https address without a query

### HttpServer::websocket()

```php
public function websocket(string $pattern, Raphp\WebSocket\WebSocketEndpoint $endpoint): void
```

Mounts a WebSocket endpoint at a GET route. Before `start()`; an endpoint is mounted on one server only.

- `@throws` \InvalidArgumentException when the pattern is not valid, or the route exists

### HttpServer::useErrorPages()

```php
public function useErrorPages(Raphp\Http\ErrorPages $pages): void
```

Answers errors with `$pages` (plan P11.4): exceptions, `HttpErrorException`s and paths with no route, as HTML or
JSON, the application's own pages if it has them, from handlers and middleware alike. Without it, errors are
answered in plain text. Before `start()`.

### HttpServer::addMiddleware()

```php
public function addMiddleware(Raphp\Http\Server\Middleware $middleware): void
```

Adds a middleware around every route; the first added is the outermost. Before `start()`.

### HttpServer::expose()

```php
public function expose(string $address, ?Raphp\Socket\ServerTlsContext $tls = NULL, bool $reusePort = false): void
```

Listens on an address: `127.0.0.1:8080`, `[::1]:8080`, `0.0.0.0:0` (a free port), or `unix:///path.sock`.
With `$tls` (see `\Raphp\Network\Tls::server()`) it speaks HTTPS there, and WebSocket over TLS (`wss://`).
Before `start()`.

### HttpServer::adopt()

```php
public function adopt(Raphp\Socket\ServerSocket $listener, bool $tls = false): void
```

Serves on a listener made elsewhere: the one an HTTP process inherited from its master (P10.5). `$tls` says
whether it was made with a TLS context.

### HttpServer::attach()

```php
public function attach(Raphp\Core\Kernel $kernel): void
```

Stops the server when the kernel shuts down (a hook; the kernel's budget bounds the wait for requests in flight).

### HttpServer::start()

```php
public function start(): void
```

Starts listening on every exposed address.

- `@throws` NetworkException when an address cannot be listened on
- `@throws` LogicException when it has already started or nothing is exposed

### HttpServer::stop()

```php
public function stop(): void
```

Stops accepting, closes WebSocket connections (1001), and lets the requests in flight finish.

### HttpServer::addresses()

```php
public function addresses(): array
```

- `@return` list<string> the addresses listened on (`127.0.0.1:43211`)

## HttpStatus

`final class Raphp\Http\HttpStatus`

The HTTP status codes by name (plan P10.11, in place of `Amp\Http\HttpStatus`, with the same names, so moving is
changing the import), and their reason phrases as RFC 9110 has them.

```php
return new Response(HttpStatus::CREATED, ['location' => "/items/{$id}"]);
```

Constants:

- `CONTINUE = 100`
- `SWITCHING_PROTOCOLS = 101`
- `PROCESSING = 102`
- `EARLY_HINTS = 103`
- `OK = 200`
- `CREATED = 201`
- `ACCEPTED = 202`
- `NON_AUTHORITATIVE_INFORMATION = 203`
- `NO_CONTENT = 204`
- `RESET_CONTENT = 205`
- `PARTIAL_CONTENT = 206`
- `MULTI_STATUS = 207`
- `ALREADY_REPORTED = 208`
- `IM_USED = 226`
- `MULTIPLE_CHOICES = 300`
- `MOVED_PERMANENTLY = 301`
- `FOUND = 302`
- `SEE_OTHER = 303`
- `NOT_MODIFIED = 304`
- `USE_PROXY = 305`
- `TEMPORARY_REDIRECT = 307`
- `PERMANENT_REDIRECT = 308`
- `BAD_REQUEST = 400`
- `UNAUTHORIZED = 401`
- `PAYMENT_REQUIRED = 402`
- `FORBIDDEN = 403`
- `NOT_FOUND = 404`
- `METHOD_NOT_ALLOWED = 405`
- `NOT_ACCEPTABLE = 406`
- `PROXY_AUTHENTICATION_REQUIRED = 407`
- `REQUEST_TIMEOUT = 408`
- `CONFLICT = 409`
- `GONE = 410`
- `LENGTH_REQUIRED = 411`
- `PRECONDITION_FAILED = 412`
- `PAYLOAD_TOO_LARGE = 413`
- `CONTENT_TOO_LARGE = 413`: RFC 9110's name for 413.
- `URI_TOO_LONG = 414`
- `UNSUPPORTED_MEDIA_TYPE = 415`
- `RANGE_NOT_SATISFIABLE = 416`
- `EXPECTATION_FAILED = 417`
- `MISDIRECTED_REQUEST = 421`
- `UNPROCESSABLE_ENTITY = 422`
- `UNPROCESSABLE_CONTENT = 422`: RFC 9110's name for 422.
- `LOCKED = 423`
- `FAILED_DEPENDENCY = 424`
- `UPGRADE_REQUIRED = 426`
- `PRECONDITION_REQUIRED = 428`
- `TOO_MANY_REQUESTS = 429`
- `REQUEST_HEADER_FIELDS_TOO_LARGE = 431`
- `UNAVAILABLE_FOR_LEGAL_REASONS = 451`
- `INTERNAL_SERVER_ERROR = 500`
- `NOT_IMPLEMENTED = 501`
- `BAD_GATEWAY = 502`
- `SERVICE_UNAVAILABLE = 503`
- `GATEWAY_TIMEOUT = 504`
- `HTTP_VERSION_NOT_SUPPORTED = 505`
- `VARIANT_ALSO_NEGOTIATES = 506`
- `INSUFFICIENT_STORAGE = 507`
- `LOOP_DETECTED = 508`
- `NOT_EXTENDED = 510`
- `NETWORK_AUTHENTICATION_REQUIRED = 511`

### HttpStatus::getReason()

```php
public static function getReason(int $code): string
```

The standard reason phrase ("Not Found"), or an empty string for a code without one.

## MasterCalls

`final readonly class Raphp\Http\MasterCalls`

Calls to the master's compute pools from an HTTP process (plan P10.5, D96): each is relayed by the master, as if the
master had made it (`Supervisor::call()` there: the same pools, routing and restarts).

### MasterCalls::__construct()

```php
public function __construct(private Raphp\Rpc\RpcPeer $master)
```

### MasterCalls::call()

```php
public function call(string $pool, string $method, array $params = [], ?float $timeout = NULL): mixed
```

- `@param` array<string, mixed> $params
- `@throws` \Raphp\Error\RpcException when the worker or the relay fails

## MemorySessionStorage

`final class Raphp\Http\MemorySessionStorage` implements `Raphp\Http\SessionStorage`, `Countable`

Sessions kept in the master's memory (plan P9.2), the default for `Sessions`: the master is one process, so
every request sees the same sessions. Bounded twice: a session not used for `$lifetime` seconds is dropped, and
past `$maxSessions` the least recently used one is dropped to make room. Memory is bounded by both (Amp's
`LocalCache` is not used: it keeps a record of every evicted entry until its lifetime ends). Sessions do not survive
a restart.

Values are stored serialized, so a session holds a copy: changing an object after setting it changes nothing
stored. Implements `SessionStorage`, as any other storage for `Sessions` does.

### MemorySessionStorage::__construct()

```php
public function __construct(
    private readonly int $maxSessions = 10000,
    private readonly int $lifetime = \Raphp\Http\Sessions::IDLE_TIMEOUT,
    ?Psr\Clock\ClockInterface $clock = NULL,
)
```

- `@param` int $maxSessions the most sessions kept; the least recently used goes first
- `@param` int $lifetime seconds a session is kept after its last use; `Sessions` also checks its own idle limit
- `@throws` InvalidArgumentException when a limit is below 1

### MemorySessionStorage::read()

```php
public function read(string $id): array
```

- `@return` array<array-key, mixed>

### MemorySessionStorage::write()

```php
public function write(string $id, array $data): void
```

- `@param` array<array-key, mixed> $data

### MemorySessionStorage::count()

```php
public function count(): int
```

How many sessions are kept now.

## Metrics

`final class Raphp\Http\Metrics` implements `Raphp\Http\Server\Middleware`

Metrics for Prometheus (plan P11.7): a middleware that counts the requests, and the text Prometheus scrapes.

- `http_requests_total{method, route, status}`: the route is the pattern that matched (`/notes/{id}`), or
  `(unmatched)`, never the path itself, so that the series stay few; an unusual method is `OTHER`.
- `http_request_duration_seconds{method, route}`: a histogram of the time to the answer's head.
- `raphp_workers{pool, state}`: the workers' members in each state, when given the workers' states.
- `raphp_event_loop_lag_seconds`: a histogram of how late a timer set every half second fires: the time the server
  could not answer anything, because some code held the loop.
- `raphp_php_memory_bytes`, `process_start_time_seconds`.

An application run by `raphp` turns it on with `withMetrics()`. The counts are this process's own.

Constants:

- `BUCKETS = array`: The default buckets of the request histogram, in seconds.

### Metrics::__construct()

```php
public function __construct(private readonly ?Closure $workerStates = NULL, array $buckets = self::BUCKETS)
```

- `@param` (Closure(): array<string, array<string, WorkerState>>)|null $workerStates the workers' states, as `$supervisor->states(...)`
- `@param` list<float> $buckets the request histogram's upper bounds, in seconds, rising
- `@throws` InvalidArgumentException when the buckets are not rising numbers above 0

### Metrics::handleRequest()

```php
public function handleRequest(Raphp\Http\Server\Request $request, Raphp\Http\Server\RequestHandler $requestHandler): Raphp\Http\Server\Response
```

### Metrics::start()

```php
public function start(): void
```

Starts measuring the event loop's lag (a timer that does not keep the loop running).

### Metrics::stop()

```php
public function stop(): void
```

### Metrics::observeLag()

```php
public function observeLag(float $seconds): void
```

Counts a lag of the event loop, in seconds (the timer does it; exposed for tests).

### Metrics::endpoint()

```php
public function endpoint(?string $token = NULL): Closure
```

The handler of the metrics page. With a token, a request must bear it (`Authorization: Bearer ...`); without,
only a request from this machine is answered.

- `@return` Closure(Request): Response

### Metrics::text()

```php
public function text(): string
```

The metrics in Prometheus' text format (0.0.4).

## RateLimit

`final class Raphp\Http\RateLimit` implements `Raphp\Http\Server\Middleware`

A limit on requests per client (plan P11.6): past it, the answer is 429 with `Retry-After`, and the handler does
not run.

```php
$routes->middleware(new RateLimit(limit: 60, seconds: 60));                       // 60 a minute per IP address
$api->middleware(new RateLimit(100, 10, RateLimitStrategy::TokenBucket,           // bursts of 100, then 10 a second
    key: static fn(Request $request): ?string => $request->getHeader('authorization')));
```

The key says whose requests count together: the client's IP address by default (behind a proxy, read the
address it passes on); return null to let a request through uncounted. Keys are kept hashed.

The counts live in this process's memory: each HTTP process counts on its own, and a restart forgets them. At most
`$maxKeys` are kept; past that the least recently seen key is dropped (and starts afresh), so a flood of new
addresses cannot fill the memory.

### RateLimit::__construct()

```php
public function __construct(
    private readonly int $limit,
    private readonly int|float $seconds,
    private readonly Raphp\Http\RateLimitStrategy $strategy = \Raphp\Http\RateLimitStrategy::FixedWindow,
    ?Closure $key = NULL,
    private readonly int $maxKeys = 100000,
    ?Psr\Clock\ClockInterface $clock = NULL,
)
```

- `@param` int $limit requests allowed in `$seconds` (the bucket's size, for a token bucket)
- `@param` int|float $seconds the window (the time to fill the bucket again)
- `@param` (Closure(Request): ?string)|null $key whose requests count together; null for the client's IP address
- `@param` int $maxKeys the most keys counted at once
- `@throws` InvalidArgumentException when the limit, the time or the size is not above 0

### RateLimit::handleRequest()

```php
public function handleRequest(Raphp\Http\Server\Request $request, Raphp\Http\Server\RequestHandler $requestHandler): Raphp\Http\Server\Response
```

### RateLimit::keys()

```php
public function keys(): int
```

How many keys are counted now: for metrics. Keys whose window has ended are let go as requests come.

## RateLimitStrategy

`enum Raphp\Http\RateLimitStrategy`

How `RateLimit` counts (plan P11.6).

Cases:

- `FixedWindow`: `$limit` requests in a window of `$seconds`, from a key's first request; the next window starts afresh. Simple and exact to explain, but a client can send `$limit` at the end of one window and `$limit` at the start of the next.
- `TokenBucket`: A bucket of `$limit` tokens, filled again at `$limit` every `$seconds`, one token a request: bursts up to `$limit`, then a steady rate.

## RequestTracing

`final readonly class Raphp\Http\RequestTracing` implements `Raphp\Http\Server\Middleware`

A trace for every request (plan P9.7): the request's id, in every log line written while it is handled, in calls
to workers and their log lines, and in the `X-Request-Id` response header; one `span http.request` line when it ends.
Add it first, so that it covers the other middleware.

```php
$server->addMiddleware(new RequestTracing(new Tracer($logger)));
// [..] raphp.INFO: span http.request {"trace":"4bf92f35...","span":"00f067aa...","parent":null,"ms":2.418,"status":"ok","method":"GET","path":"/users/42","code":200}
```

The id is made here unless `$trustHeaders` is true: then a valid `traceparent` (W3C Trace Context) or
`X-Request-Id` header from the client is continued. Trust them only behind a proxy that sets or clears them.

Constants:

- `HEADER = 'x-request-id'`: The response header that carries the request's id.

### RequestTracing::__construct()

```php
public function __construct(private Raphp\Tracing\Tracer $tracer, private bool $trustHeaders = false)
```

### RequestTracing::id()

```php
public static function id(): ?string
```

The id of the request being handled: its trace id. Null outside a request (or without this middleware).

### RequestTracing::handleRequest()

```php
public function handleRequest(Raphp\Http\Server\Request $request, Raphp\Http\Server\RequestHandler $requestHandler): Raphp\Http\Server\Response
```

## Router

`final class Raphp\Http\Router` implements `Raphp\Http\Server\RequestHandler`

Finds the handler for a request by its method and path (plan P7.2). Patterns are paths whose segments may be
`{name}`: `/files/{id}` matches `/files/42` with `id` = `42`. A path no route has is 404; a path with routes for
other methods is 405 with an `Allow` header. `HEAD` is answered by a `GET` route when there is no `HEAD` one.

The path is split at its slashes first and each segment decoded after (plan P9.5), so a parameter may hold any
text, `/` included (sent as `%2F`), and an encoded slash never moves a segment boundary. A route may have a name,
for `self::path()` and `UrlGenerator`.

Constants:

- `PARAMETERS = 'raphp.route.parameters'`: The request attribute that holds the matched parameters.
- `ROUTE = 'raphp.route.pattern'`: The request attribute that holds the pattern of the route that matched (`/notes/{id}`), for metrics (P11.7).
- `UNMATCHED = 'raphp.route.unmatched'`: The request attribute set when no route matched: the 404 or 405 is the router's own (error pages replace it).

### Router::add()

```php
public function add(
    string $method,
    string $pattern,
    Raphp\Http\Server\RequestHandler $handler,
    ?string $name = NULL,
): void
```

- `@param` string|null $name a name to build its URL by (`self::path()`); unique
- `@throws` InvalidArgumentException when the method, the pattern or the name is not valid, or the route or the name exists already

### Router::handleRequest()

```php
public function handleRequest(Raphp\Http\Server\Request $request): Raphp\Http\Server\Response
```

### Router::path()

```php
public function path(string $name, array $parameters = []): string
```

The path of a named route with its parameters filled in, each encoded so that it comes back unchanged:
`path('file', ['id' => 'a b/c'])` for `/files/{id}` is `/files/a%20b%2Fc`.

- `@param` array<string, string|int> $parameters one for each `{name}` of the pattern, none other
- `@throws` InvalidArgumentException when there is no such route, or a parameter is missing, empty or unknown

### Router::parameters()

```php
public static function parameters(Raphp\Http\Server\Request $request): array
```

The parameters of the route that matched this request (`/files/{id}` gives `['id' => '42']`).

- `@return` array<string, string>

## Routes

`final class Raphp\Http\Routes`

Where an application's routes are declared (D99): what `routes/web.php` is given. It adds to an
`HttpServer`'s router, with what the router alone does not have: groups with a path prefix, middleware of
their own and a name prefix, and controllers written as `[Class::class, 'method']`, made by the container.

```php
return static function (Routes $routes): void {
    $routes->get('/', [HomeController::class, 'index'], name: 'home');
    $routes->group(prefix: '/notes', middleware: [RequireLogin::class], name: 'notes.', routes: static function (Routes $notes): void {
        $notes->get('', [NoteController::class, 'list'], name: 'list');        // GET /notes, "notes.list"
        $notes->post('/{id}', [NoteController::class, 'save'], name: 'save');  // POST /notes/{id}
    });
};
```

A route's middleware runs inside the server's own (added with `HttpServer::addMiddleware()` or
`self::middleware()`), the group's outermost first. A middleware or a controller given by its class is taken
from the container when the route is declared, so a mistake shows at start rather than at the first request; like
any service it is made once and shared, so it keeps no state of one request.
Raphp keeps no global state: there is no static `Route::` facade, only the registrar each file is given.

### Routes::__construct()

```php
public function __construct(
    private readonly Raphp\Http\HttpServer $server,
    private readonly Psr\Container\ContainerInterface $container,
    private readonly string $prefix = '',
    private readonly array $middleware = [],
    private readonly string $namePrefix = '',
)
```

- `@param` list<Middleware> $middleware the middleware of the groups this registrar is inside, outermost first

### Routes::get()

```php
public function get(
    string $path,
    Raphp\Http\Server\RequestHandler|Closure|array $handler,
    ?string $name = NULL,
): void
```

- `@param` RequestHandler|Closure(Request): Response|array{class-string, string} $handler

### Routes::post()

```php
public function post(
    string $path,
    Raphp\Http\Server\RequestHandler|Closure|array $handler,
    ?string $name = NULL,
): void
```

- `@param` RequestHandler|Closure(Request): Response|array{class-string, string} $handler

### Routes::put()

```php
public function put(
    string $path,
    Raphp\Http\Server\RequestHandler|Closure|array $handler,
    ?string $name = NULL,
): void
```

- `@param` RequestHandler|Closure(Request): Response|array{class-string, string} $handler

### Routes::patch()

```php
public function patch(
    string $path,
    Raphp\Http\Server\RequestHandler|Closure|array $handler,
    ?string $name = NULL,
): void
```

- `@param` RequestHandler|Closure(Request): Response|array{class-string, string} $handler

### Routes::delete()

```php
public function delete(
    string $path,
    Raphp\Http\Server\RequestHandler|Closure|array $handler,
    ?string $name = NULL,
): void
```

- `@param` RequestHandler|Closure(Request): Response|array{class-string, string} $handler

### Routes::match()

```php
public function match(
    array $methods,
    string $path,
    Raphp\Http\Server\RequestHandler|Closure|array $handler,
    ?string $name = NULL,
): void
```

One handler for several methods; the name, if any, goes to the first.

- `@param` non-empty-list<string> $methods
- `@param` RequestHandler|Closure(Request): Response|array{class-string, string} $handler

### Routes::group()

```php
public function group(Closure $routes, string $prefix = '', array $middleware = [], string $name = ''): void
```

Routes that share a path prefix, middleware and a name prefix. Groups nest: the prefixes add up, and an inner
group's middleware runs inside the outer's.

- `@param` Closure(self): void $routes
- `@param` list<Middleware|class-string<Middleware>> $middleware

### Routes::middleware()

```php
public function middleware(Raphp\Http\Server\Middleware|string $middleware): void
```

Middleware for every route of the server, as `HttpServer::addMiddleware()`; outside any group's.

- `@param` Middleware|class-string<Middleware> $middleware

## ServerLimits

`final readonly class Raphp\Http\ServerLimits`

What a client can make the HTTP server hold or wait for (plan P7.2). A body over `bodyBytes` is answered 413 as soon
as it passes the limit, without being read whole; headers over `headerBytes` are answered 431.

### ServerLimits::__construct()

```php
public function __construct(
    public int $bodyBytes = 1048576,
    public int $headerBytes = 32768,
    public int $streamTimeout = 15,
    public int $connectionTimeout = 60,
    public int $connections = 1000,
    public int $connectionsPerIp = 10,
    public int $concurrentRequests = 1000,
    public bool $compression = true,
)
```

- `@param` int $bodyBytes largest request body read (Amp's default is 128 KiB; this is mine)
- `@param` int $headerBytes largest request head
- `@param` int $streamTimeout seconds a request's body or a response's sending may stall
- `@param` int $connectionTimeout seconds an idle keep-alive connection is kept
- `@param` int $connections connections at once, for the whole server
- `@param` int $connectionsPerIp connections at once from one address (localhost is not limited)
- `@param` int $concurrentRequests requests handled at once
- `@throws` InvalidArgumentException when a limit is below 1

## Session

`final class Raphp\Http\Session`

One browser's session, for one request (plan P9.2). Get it in a handler with `self::of()`; the
`Sessions` middleware loads it and saves it.

```php
$session = Session::of($request);
$count = $session->get('count', 0) + 1;
$session->set('count', $count);
```

The first `get()` or `set()` of a request locks the session until the response is ready, so two requests of the
same browser take turns and neither loses the other's change. A request that never touches the session waits for
nothing. `self::save()` ends the turn early.

Values may be anything PHP can serialize; keep them small (scalars and arrays). Nothing is saved when the handler
fails (a 5xx response).

### Session::of()

```php
public static function of(Raphp\Http\Server\Request $request): Raphp\Http\Session
```

The session of a request.

- `@throws` LogicException when the server has no `Sessions` middleware

### Session::get()

```php
public function get(string $key, mixed $default = NULL): mixed
```

A value, or `$default` when the session has none under that key.

### Session::has()

```php
public function has(string $key): bool
```

### Session::all()

```php
public function all(): array
```

- `@return` array<array-key, mixed> every value, by key (a key like "7" comes back as the integer 7, as in any PHP array)

### Session::set()

```php
public function set(string $key, mixed $value): void
```

Sets a value. Starts a session (and its cookie) if the browser has none.

- `@throws` SessionException when the session would be larger than its limit

### Session::remove()

```php
public function remove(string $key): void
```

### Session::clear()

```php
public function clear(): void
```

Ends the session: its values are deleted and the browser's cookie with them (logging out).

### Session::regenerate()

```php
public function regenerate(): void
```

Gives the session a new id, keeping its values; the old id stops working at once. Call it when the visitor
logs in or gains rights, so an id someone else saw or planted is worth nothing.

### Session::save()

```php
public function save(): void
```

Saves now and lets other requests of this browser go on. A later `get()` or `set()` in this request locks the
session again and reads it afresh.

- `@throws` SessionException when the session is larger than its limit

## SessionException

`final class Raphp\Http\SessionException` extends `RuntimeException`

A session could not be saved as asked: above all, it would be larger than its limit (plan P9.2).

## SessionStorage

`interface Raphp\Http\SessionStorage`

Where `Sessions` keeps sessions: `MemorySessionStorage` by default, or your own (a database, Redis). The
same two methods as Amp's `SessionStorage`, so a storage written for it changes its import only.

### SessionStorage::read()

```php
abstract public function read(string $id): array
```

The values of session `$id`; `[]` when there is none.

- `@return` array<array-key, mixed>

### SessionStorage::write()

```php
abstract public function write(string $id, array $data): void
```

Keeps the values of session `$id`; `[]` deletes it.

- `@param` array<array-key, mixed> $data

## Sessions

`final readonly class Raphp\Http\Sessions` implements `Raphp\Http\Server\Middleware`

Sessions for an HTTP server (plan P9.2): a middleware that gives each request its browser's `Session`, by a
random id in a cookie, and saves it when the handler is done (Raphp's own since P10.8; amphp/http-server-session
before). One request of a browser at a time changes its session (a lock per session id, in this process). Limits:

- a session ends after `$idleTimeout` seconds unused and `$maxAge` seconds after it began, whatever the storage;
- an id the browser sends that is unknown or ended is never taken up: a new session gets a new id;
- a session is at most `$maxBytes` (serialized); setting more throws `SessionException`;
- the cookie has the `Cookies` defaults (`HttpOnly`, `SameSite=Lax`, `Secure` over TLS) and ends with the
  browser session; responses that use a session are `Cache-Control: private`.

```php
$server->addMiddleware(new Sessions());
$server->route('GET', '/', function (Request $request): Response {
    $session = Session::of($request);
    $session->set('visits', $session->get('visits', 0) + 1);
    ...
});
```

By default the sessions live in the master's memory (`MemorySessionStorage`, at most 10,000).

Constants:

- `IDLE_TIMEOUT = 1800`: Seconds a session lives unused, by default: 30 minutes.
- `MAX_AGE = 28800`: Seconds a session lives at most, by default: 8 hours.
- `MAX_BYTES = 8192`: The largest session by default, in bytes (serialized).

### Sessions::__construct()

```php
public function __construct(
    ?Raphp\Http\SessionStorage $storage = NULL,
    private int $idleTimeout = self::IDLE_TIMEOUT,
    private int $maxAge = self::MAX_AGE,
    private int $maxBytes = self::MAX_BYTES,
    private string $cookieName = 'session',
    ?Raphp\Http\Cookies $cookies = NULL,
    ?Psr\Clock\ClockInterface $clock = NULL,
)
```

- `@param` SessionStorage|null $storage where sessions are kept; null for `MemorySessionStorage` in this process
- `@param` Cookies|null $cookies the cookie's attributes (`secure:`, `sameSite:`, `path:`, `domain:`); its keys are not used
- `@throws` InvalidArgumentException when a limit is not usable

### Sessions::handleRequest()

```php
public function handleRequest(Raphp\Http\Server\Request $request, Raphp\Http\Server\RequestHandler $requestHandler): Raphp\Http\Server\Response
```

## UploadedFile

`final class Raphp\Http\UploadedFile`

A file sent in a form (plan P9.3), already written to a temporary file by `FormReader`. The temporary file is
deleted when this object goes away (at the end of the request, as a rule) unless `self::moveTo()` kept it.

The name and type are what the browser said, not facts: never use the name as a path, and check the content
yourself when the type matters.

### UploadedFile::__destruct()

```php
public function __destruct()
```

### UploadedFile::field()

```php
public function field(): string
```

The form field it came in.

### UploadedFile::clientName()

```php
public function clientName(): string
```

The file name the browser sent, without any folder part. Untrusted: show it, never build a path from it.

### UploadedFile::clientType()

```php
public function clientType(): string
```

The media type the browser sent (`application/octet-stream` when none). Untrusted.

### UploadedFile::size()

```php
public function size(): int
```

Its size in bytes.

### UploadedFile::path()

```php
public function path(): string
```

Where it is now: a temporary file until `self::moveTo()`. Read it with `Filesystem::openRead()`.

### UploadedFile::moveTo()

```php
public function moveTo(string $path): void
```

Moves it to `$path` and keeps it there. A rename, so it is quick when `$path` is on the same filesystem as the
upload folder; across filesystems PHP copies it, which stops the event loop for a large file.

- `@throws` RuntimeException when it cannot be moved

## Uri

`final class Raphp\Http\Uri` implements `Psr\Http\Message\UriInterface`

A URI (RFC 3986), as PSR-7 has it (plan P10.8, in place of league/uri): `self::parse()` checks it, the
`with...()` methods return changed copies, `self::resolve()` resolves a reference against it (section 5.2),
and `self::getOrigin()` gives the origin a browser sends. The scheme and host are kept in lower case.

Non-ASCII characters are taken as they are in the host (an internationalised name is not converted to punycode)
and must be percent-encoded elsewhere; spaces and control characters are refused everywhere.

### Uri::parse()

```php
public static function parse(string $uri): Raphp\Http\Uri
```

- `@throws` InvalidArgumentException when `$uri` is not a URI or a relative reference

### Uri::resolve()

```php
public function resolve(Psr\Http\Message\UriInterface|string $reference): Raphp\Http\Uri
```

`$reference` resolved against this URI (RFC 3986 section 5.2.2), dot segments removed.

### Uri::getOrigin()

```php
public function getOrigin(): ?string
```

The origin a browser sends in `Origin` (`https://example.org`, `http://localhost:8080`): scheme, host and a
port that is not the scheme's default. Null for a scheme without one (`file:`, `data:`, `mailto:`).

### Uri::getScheme()

```php
public function getScheme(): string
```

### Uri::getAuthority()

```php
public function getAuthority(): string
```

### Uri::getUserInfo()

```php
public function getUserInfo(): string
```

### Uri::getHost()

```php
public function getHost(): string
```

### Uri::getPort()

```php
public function getPort(): ?int
```

The port, or null when there is none or it is the scheme's default (as PSR-7 has it).

### Uri::getPath()

```php
public function getPath(): string
```

### Uri::getQuery()

```php
public function getQuery(): string
```

### Uri::getFragment()

```php
public function getFragment(): string
```

### Uri::withScheme()

```php
public function withScheme(string $scheme): Raphp\Http\Uri
```

### Uri::withUserInfo()

```php
public function withUserInfo(string $user, ?string $password = NULL): Raphp\Http\Uri
```

### Uri::withHost()

```php
public function withHost(string $host): Raphp\Http\Uri
```

### Uri::withPort()

```php
public function withPort(?int $port): Raphp\Http\Uri
```

### Uri::withPath()

```php
public function withPath(string $path): Raphp\Http\Uri
```

### Uri::withQuery()

```php
public function withQuery(string $query): Raphp\Http\Uri
```

### Uri::withFragment()

```php
public function withFragment(string $fragment): Raphp\Http\Uri
```

### Uri::__toString()

```php
public function __toString(): string
```

## Url

`final class Raphp\Http\Url`

URL helpers (plan P8.1) over `Uri` (RFC 3986; league/uri until P10.8), for what is easy to get wrong by hand:
resolving a link against the page it is on, adding query parameters with the right escaping, and the origin to
compare with an `Origin` header. For anything more, use `Uri` itself.

### Url::resolve()

```php
public static function resolve(string $base, string $reference): string
```

`$reference` resolved against `$base` (RFC 3986 section 5): `resolve('https://a.example/x/y', '../z?q')` is
`https://a.example/z?q`; an absolute reference is returned normalized.

- `@throws` InvalidArgumentException when either is not a valid URL or reference

### Url::withQuery()

```php
public static function withQuery(string $url, array $parameters): string
```

The URL with these query parameters set: each replaces every parameter of that name already there, the others
stay, in order. A value of null removes the name. Escaped as RFC 3986 (`%20` for a space).

- `@param` array<array-key, string|int|float|bool|null> $parameters (a numeric name is an int key in PHP)
- `@throws` InvalidArgumentException when the URL is not valid

### Url::origin()

```php
public static function origin(string $url): ?string
```

The URL's origin as a browser sends it in `Origin`: scheme, host and a port that is not the default
(`https://example.org`, `http://localhost:8080`). Null for a URL that has none (`file:`, `data:`).

- `@throws` InvalidArgumentException when the URL is not valid

## UrlGenerator

`final readonly class Raphp\Http\UrlGenerator`

URLs of named routes (plan P9.5), from `HttpServer::urls()`. Parameters and query values may be any text; they
are encoded so that the route receives them unchanged.

```php
$server->route('GET', '/users/{id}', $showUser, name: 'user');
$urls = $server->urls(base: 'https://example.org');
$urls->path('user', ['id' => 42], ['tab' => 'posts']);   // /users/42?tab=posts
$urls->absolute('user', ['id' => 42]);                  // https://example.org/users/42
```

### UrlGenerator::path()

```php
public function path(string $name, array $parameters = [], array $query = []): string
```

The path of a named route, with a query: `/users/42?tab=posts`. In the query, a list repeats its key (`tag=a&tag=b`,
read back with `getQueryParameterArray('tag')`), null is left out, and true and false are 1 and 0.

- `@param` array<string, string|int> $parameters one for each `{name}` of the route's pattern
- `@param` array<string, mixed> $query checked: text, numbers, booleans, null, or lists of those
- `@throws` InvalidArgumentException when there is no such route, a parameter is missing, empty or unknown, or a query value is not one of those

### UrlGenerator::absolute()

```php
public function absolute(string $name, array $parameters = [], array $query = []): string
```

The full URL of a named route, from the base: `https://example.org/users/42`.

- `@param` array<string, string|int> $parameters
- `@param` array<string, mixed> $query checked: text, numbers, booleans, null, or lists of those
- `@throws` LogicException when no base was given
- `@throws` InvalidArgumentException as for `self::path()`

### UrlGenerator::signed()

```php
public function signed(string $name, array $parameters = [], array $query = [], int $seconds = 3600): string
```

A URL that works only as given and only for `$seconds`: a download link, an e-mail confirmation. Its route must
be guarded by `UrlSigner::protect()`. Absolute when a base was given, a path otherwise.

- `@param` array<string, string|int> $parameters
- `@param` array<string, mixed> $query checked: text, numbers, booleans, null, or lists of those
- `@throws` LogicException when no signer was given
- `@throws` InvalidArgumentException as for `self::path()`, or when the query uses `expires` or `signature`

## UrlSigner

`final readonly class Raphp\Http\UrlSigner`

Signed URLs (plan P9.5): a link that stops working when anything in its path or query is changed, or when it has
expired. Make them with `UrlGenerator::signed()`; guard their routes with `self::protect()`.

```php
$signer = new UrlSigner([$key]);
$server->route('GET', '/invoices/{id}', $signer->protect($download), name: 'invoice');
$urls = $server->urls(base: 'https://example.org', signer: $signer);
$link = $urls->signed('invoice', ['id' => 7], seconds: 600);
// https://example.org/invoices/7?expires=1796240000&signature=...
```

The signature covers the path and the query, not the host, so a link keeps working behind a proxy. Keys are a list,
as for `Cookies`: the first signs, all are tried when checking.

### UrlSigner::__construct()

```php
public function __construct(array $keys, ?Psr\Clock\ClockInterface $clock = NULL)
```

- `@param` list<string> $keys secret keys of `Crypto::KEY_BYTES` bytes; at least one
- `@throws` InvalidArgumentException when there is no key or one has the wrong length

### UrlSigner::sign()

```php
public function sign(string $pathAndQuery, int $seconds): string
```

Signs a path with its query (`/files/7?size=small`): adds `expires` and, last, `signature`.

- `@throws` InvalidArgumentException when `$seconds` is below 1 or the query already has `expires` or `signature`

### UrlSigner::check()

```php
public function check(Raphp\Http\Server\Request $request): ?string
```

Why a request's URL is not a valid signed one, or null when it is.

### UrlSigner::protect()

```php
public function protect(Raphp\Http\Server\RequestHandler|Closure $handler): Raphp\Http\Server\RequestHandler
```

A handler that lets a request through to `$handler` only with a valid signed URL, and answers 403 with the
reason otherwise.

- `@param` RequestHandler|Closure(Request): Response $handler
