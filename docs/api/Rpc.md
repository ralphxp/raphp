# `Raphp\Rpc`

Generated from the code; do not edit by hand ([index](README.md)).

## AttributeHandlers

`final readonly class Raphp\Rpc\AttributeHandlers`

Turns the methods of a `MethodCatalog` into handlers of a `HandlerRegistry`, with the
services that own them taken from a PSR-11 container.

Every service is fetched here, once, at boot, and not when the first call arrives: building a
service inside a request's Fiber could suspend, and PHP-DI's loop guard does not know about
Fibers (finding F26, risk R24).

### AttributeHandlers::__construct()

```php
public function __construct(private Psr\Container\ContainerInterface $container)
```

### AttributeHandlers::build()

```php
public function build(Raphp\Rpc\MethodCatalog $catalog): Raphp\Rpc\HandlerRegistry
```

A new registry holding every method of the catalog.

- `@throws` LogicException when a service or a method cannot be set up

### AttributeHandlers::register()

```php
public function register(Raphp\Rpc\HandlerRegistry $registry, Raphp\Rpc\MethodCatalog $catalog): void
```

Adds every method of the catalog to the registry.

- `@throws` LogicException when a service or a method cannot be set up, or a name is already registered

## Blob

`final class Raphp\Rpc\Blob` implements `JsonSerializable`

A payload too large for a message, passed to a worker beside it (plan P8.3): the master writes it into a memory
file, the call carries only a reference, and the worker reads the file through `/proc`. Neither side holds it whole
unless it asks to, and the 8 MiB line limit does not apply.

```php
// master
$sha = $supervisor->call('importer', 'ingest', ['file' => Blob::fromStream($upload, maxBytes: 1 << 30)]);

// worker
#[RpcMethod('ingest')]
public function ingest(Blob $file): string { foreach ($file->stream() as $chunk) { ... } }
```

- **From the master to its workers only.** A worker accepts a blob only from its parent process; a worker's own
  blobs are not sent back (a later step, if needed).
- **Keep the blob until the call returns.** The memory file lives as long as the `Blob` object (it is closed when
  the object goes, or by `self::close()`); a worker that reads after that is refused, never given another file
  (the reference names the file, and the name is checked).
- Its memory is the kernel's (shared memory of the master), not PHP's: it does not count against `memory_limit`.
- Not in a worker restricted by Landlock: it may not look into its parent's descriptors (F91).
- On x86_64 Linux a memory file (ext-ffi, like `MemoryFile`). Elsewhere, on macOS, Windows and other Linux
  machines (D98, plan P10.13), a file in a folder of the master's own in the temporary folder, readable by this user
  only, deleted when the blob is let go: there it is not sealed, and its bytes are on disk rather than in memory.

Constants:

- `MARKER = '$raphp.blob'`: The key of the reference in a call's parameters.

### Blob::fromString()

```php
public static function fromString(string $bytes): Raphp\Rpc\Blob
```

- `@throws` LibcException when memory files cannot be made here

### Blob::fromStream()

```php
public static function fromStream(
    Raphp\Stream\ReadableStream $source,
    int $maxBytes,
    ?Raphp\Async\Cancellation $cancellation = NULL,
): Raphp\Rpc\Blob
```

Copies a stream into a new blob, a chunk at a time: the stream is never held whole.

- `@throws` InvalidArgumentException when the stream has more than `$maxBytes`
- `@throws` LibcException when memory files cannot be made here
- `@throws` StreamException when the stream fails

### Blob::fromParam()

```php
public static function fromParam(mixed $value): Raphp\Rpc\Blob
```

The blob a request's parameter refers to, in the worker: the reference is checked (from the parent process,
the named memory file, the size announced) before it is taken.

- `@throws` InvalidParamsException when the value is not a blob reference this process can read

### Blob::size()

```php
public function size(): int
```

### Blob::stream()

```php
public function stream(): Raphp\Stream\ReadableStream
```

The bytes, as a stream read a chunk (1 MiB) at a time, from the start; each call gives a new stream.

- `@throws` LibcException when the memory file is gone (the master let the blob go)

### Blob::buffer()

```php
public function buffer(): string
```

The bytes as one string: the whole payload in memory, once. Prefer `self::stream()` for large ones.

- `@throws` LibcException
- `@throws` StreamException

### Blob::close()

```php
public function close(): void
```

Lets the memory file or the blob file go (the master's side; nothing in a worker).

### Blob::jsonSerialize()

```php
public function jsonSerialize(): array
```

The reference a call carries.

- `@return` array{'$raphp.blob': array{pid: int, fd?: int, name: string, size: int}}
- `@throws` LogicException for a blob that was received, or closed: only the process that made it can send it

## HandlerRegistry

`final class Raphp\Rpc\HandlerRegistry` implements `Raphp\Rpc\RpcHandler`

Maps method names to handlers, and is itself the `RpcHandler` at the end of a chain.

A handler is a closure that takes the `RpcRequest` and the cancellation and returns the
result (anything JSON can carry). Whatever it throws is turned into an error response by the
middleware or by the connection. An unknown method is answered with `E_METHOD_NOT_FOUND`.

### HandlerRegistry::register()

```php
public function register(string $method, Closure $handler): void
```

- `@param` Closure(RpcRequest, ?Cancellation): mixed $handler
- `@throws` LogicException when the method already has a handler

### HandlerRegistry::has()

```php
public function has(string $method): bool
```

### HandlerRegistry::methods()

```php
public function methods(): array
```

- `@return` list<string>

### HandlerRegistry::handle()

```php
public function handle(Raphp\Rpc\RpcRequest $request, ?Raphp\Async\Cancellation $cancellation = NULL): Raphp\Rpc\RpcResponse
```

## MethodCatalog

`final readonly class Raphp\Rpc\MethodCatalog`

The RPC methods that classes declare with `#[RpcMethod]`, read from the attributes alone: no
object is needed. A process that only calls a method can build the same catalog from the
shared contract class to learn which methods are `#[Idempotent]`.

Mistakes are refused when the catalog is built, not when a call arrives: a duplicate name, an
empty or too long name, an attribute on a method that is not public or is static, and
`#[Idempotent]` on a method that is not an RPC method.

### MethodCatalog::fromClasses()

```php
public static function fromClasses(array $classes): Raphp\Rpc\MethodCatalog
```

- `@param` list<string> $classes
- `@throws` LogicException when an attribute is misused or a name is used twice

### MethodCatalog::has()

```php
public function has(string $name): bool
```

### MethodCatalog::get()

```php
public function get(string $name): ?Raphp\Rpc\MethodDescriptor
```

### MethodCatalog::isIdempotent()

```php
public function isIdempotent(string $name): bool
```

Whether the method is declared `#[Idempotent]`. False for a method that is unknown.

### MethodCatalog::all()

```php
public function all(): array
```

- `@return` list<MethodDescriptor>

## MethodDescriptor

`final readonly class Raphp\Rpc\MethodDescriptor`

What the attributes say about one RPC method (see `MethodCatalog`).

### MethodDescriptor::__construct()

```php
public function __construct(public string $name, public string $class, public string $method, public bool $idempotent)
```

- `@param` class-string $class

## MiddlewareStack

`final readonly class Raphp\Rpc\MiddlewareStack`

An ordered list of `RpcMiddleware`. `self::wrap()` builds the onion around a final
handler: the first middleware in the list runs first and sees the response last.

### MiddlewareStack::__construct()

```php
public function __construct(private array $middleware = [])
```

- `@param` list<RpcMiddleware> $middleware

### MiddlewareStack::wrap()

```php
public function wrap(Raphp\Rpc\RpcHandler $final): Raphp\Rpc\RpcHandler
```

## NullProgressReporter

`final readonly class Raphp\Rpc\NullProgressReporter` implements `Raphp\Rpc\ProgressReporter`

A `ProgressReporter` that reports nowhere: for requests that did not arrive over a
connection, and for tests.

### NullProgressReporter::report()

```php
public function report(array $params = []): void
```

## ProgressReporter

`interface Raphp\Rpc\ProgressReporter`

How a handler tells the caller how far it has got: each report becomes an `evt` message with
`ref` set to the request's id (FRAMEWORK 6.4). Reporting may wait when the connection is
backed up, and does nothing once the connection is closed.

### ProgressReporter::report()

```php
abstract public function report(array $params = []): void
```

- `@param` array<array-key, mixed> $params

## RpcHandler

`interface Raphp\Rpc\RpcHandler`

Something that answers a call: the end of a middleware chain, or the next link in it.

It may wait for I/O; because it runs in a Fiber it reads as ordinary sequential code.

### RpcHandler::handle()

```php
abstract public function handle(Raphp\Rpc\RpcRequest $request, ?Raphp\Async\Cancellation $cancellation = NULL): Raphp\Rpc\RpcResponse
```

## RpcMiddleware

`interface Raphp\Rpc\RpcMiddleware`

One layer around a call, shaped like PSR-15 (FRAMEWORK 4.8). It may change the request, pass it
on with `$next->handle()`, change the response, or answer without calling `$next` at all (a
short circuit). Layers run in registration order, the first outermost.

### RpcMiddleware::process()

```php
abstract public function process(
    Raphp\Rpc\RpcRequest $request,
    Raphp\Rpc\RpcHandler $next,
    ?Raphp\Async\Cancellation $cancellation = NULL,
): Raphp\Rpc\RpcResponse
```

## RpcPeer

`final class Raphp\Rpc\RpcPeer`

One end of an RPC connection. Both ends are the same class: either may call the other
(FRAMEWORK 6.4).

**Calling.** `self::call()` sends a request and waits for its answer. Calls run at the same
time and answers may come back in any order. A call can report progress to its caller, be
cancelled, and time out; either way a `cancel` message tells the other side to stop. A failed
call throws the `RpcException` the other side sent (or one made here: `E_TIMEOUT`,
`E_CANCELLED`, `E_WORKER_UNAVAILABLE`, `E_WORKER_CRASHED`).

**Answering.** A request from the other side goes through the inbound middleware to the
handler, in its own fiber. What the handler throws becomes an error response: an
`RpcException` keeps its code, cancellation becomes `E_CANCELLED`, anything else becomes
`E_INTERNAL` with a message that tells nothing (the exception is logged here instead).

**Closing.** When the connection ends, every call still waiting fails: with `E_WORKER_CRASHED`
when the other side vanished without saying `bye` (a `bye` closes the connection at once, so
what follows it is never read), with `E_WORKER_UNAVAILABLE` after a local
`self::close()` or a `bye` (unless the `bye` names an error code, which the calls then
fail with). A protocol violation by the other side fails the calls with that error and closes
the connection after a last `bye` that names it. `self::shutdown()` does the same on purpose.

**Handshake and heartbeat (FRAMEWORK 6.5, 6.8).** With a `hello` given, each side sends it first
and expects the other's before anything else; a different protocol version, a second `hello`,
another message first, or none in time ends the connection with `bye` and `E_PROTOCOL`. With a
ping interval set, a `ping` goes out after that much silence, and the peer is declared dead after
a number of silent intervals. Silence means no bytes at all, not no `pong`: a peer in the middle
of a huge message is alive, even though its `pong` waits behind that message (finding R19).

**Never blocking the reader.** One fiber reads and another writes. The reader only queues what
it needs to send, so two peers that both send a lot cannot block each other (finding F38).
Senders that are not the reader wait when the outbound queue is full.

### RpcPeer::__construct()

```php
public function __construct(
    private readonly Raphp\Ipc\Transport\Transport $transport,
    private readonly Raphp\Ipc\Codec\Codec $codec,
    private readonly Raphp\Ipc\Message\EnvelopeReader $reader,
    private readonly Psr\Log\LoggerInterface $logger,
    Raphp\Rpc\RpcHandler $handler,
    private readonly Raphp\Rpc\RpcPeerOptions $options = new \Raphp\Rpc\RpcPeerOptions(),
    Raphp\Rpc\MiddlewareStack $inboundMiddleware = new \Raphp\Rpc\MiddlewareStack(),
    Raphp\Rpc\MiddlewareStack $outboundMiddleware = new \Raphp\Rpc\MiddlewareStack(),
    private readonly ?Closure $onEvent = NULL,
    private readonly ?Raphp\Ipc\Message\Hello $hello = NULL,
)
```

- `@param` RpcHandler $handler answers the other side's requests, usually a `HandlerRegistry`
- `@param` (Closure(string, array<array-key, mixed>): void)|null $onEvent called for each event that belongs to no request, with its method and params
- `@param` Hello|null $hello what this side announces first; null means no handshake is used

### RpcPeer::start()

```php
public function start(): void
```

Starts reading and writing. Call it once.

- `@throws` LogicException when called twice

### RpcPeer::remote()

```php
public function remote(): ?Raphp\Ipc\Message\Hello
```

The other side's `hello`, or null while it has not arrived (or when no handshake is used).

### RpcPeer::awaitHandshake()

```php
public function awaitHandshake(?Raphp\Async\Cancellation $cancellation = NULL): Raphp\Ipc\Message\Hello
```

Waits for the other side's `hello` and returns it.

- `@throws` LogicException when this peer was built without a `hello`, so there is no handshake
- `@throws` RpcException when the handshake fails or the connection ends first
- `@throws` CancelledException

### RpcPeer::shutdown()

```php
public function shutdown(string $reason = 'shutdown'): void
```

Ends the connection on purpose: calls still waiting fail with `E_WORKER_UNAVAILABLE`, requests
being handled are cancelled, and a last `bye` with the given reason is sent before the
connection is closed (within the flush timeout). Returns at once; use `self::awaitClosed()`
to wait for the end.

### RpcPeer::call()

```php
public function call(
    string $method,
    array $params = [],
    ?float $timeout = NULL,
    ?Closure $onProgress = NULL,
    ?Raphp\Async\Cancellation $cancellation = NULL,
): mixed
```

Calls a method on the other side and waits for the result.

- `@param` array<array-key, mixed> $params
- `@param` float|null $timeout seconds to wait for the answer, counted from this call; null waits without limit
- `@param` (Closure(array<array-key, mixed>, string): void)|null $onProgress called for each progress event of this call; it runs on the read loop, so it must be quick
- `@throws` RpcException when the call fails

### RpcPeer::notify()

```php
public function notify(string $method, array $params = [], ?Raphp\Async\Cancellation $cancellation = NULL): void
```

Sends an event that belongs to no request and expects no answer. Waits when the outbound
queue is full.

- `@param` array<array-key, mixed> $params
- `@throws` RpcException when the connection is closed, or the event cannot be encoded
- `@throws` CancelledException

### RpcPeer::close()

```php
public function close(): void
```

Closes the connection now. Calls still waiting fail with `E_WORKER_UNAVAILABLE`, requests
being handled are cancelled, and nothing more is written.

### RpcPeer::isClosed()

```php
public function isClosed(): bool
```

### RpcPeer::closedBecause()

```php
public function closedBecause(): ?Raphp\Error\RpcException
```

Why the connection ended: the error calls were failed with. Null while it is open.

### RpcPeer::awaitClosed()

```php
public function awaitClosed(?Raphp\Async\Cancellation $cancellation = NULL): void
```

Waits until the connection is closed and every request being handled has finished.

## RpcPeerOptions

`final readonly class Raphp\Rpc\RpcPeerOptions`

Limits of one `RpcPeer`. The defaults are my numbers, not measured ones: P2.13 checks
them (FRAMEWORK 6.8).

- `maxInFlight`: calls this side has sent and not had answered. A call over the limit waits.
- `maxQueuedCalls`: calls waiting for a free slot. A call over this fails with `E_WORKER_UNAVAILABLE`.
- `maxInbound`: requests from the peer being handled at once. One over the limit is answered
  with `E_WORKER_UNAVAILABLE`.
- `outboundBuffer`: messages waiting to be written. A sender that finds it full waits.
- `outboundBytes`: bytes waiting to be written (P8.3, F48). A sender that finds them at or over
  the budget waits, before its message is encoded; one message always goes when nothing waits,
  so the queue holds at most this plus one message (8 MiB at most).
- `inboundBytes`: memory that the requests from the peer being handled may hold, measured as what
  decoding each took (P8.4: a line of 8 MiB can decode to 64 MiB). A request that would go over is
  answered with `E_WORKER_UNAVAILABLE`, unless none is being handled (one always goes).
- `pingInterval`: seconds of silence after which a `ping` is sent; null turns the heartbeat off.
  The peer is declared dead after `missedPings` intervals with nothing heard at all (FRAMEWORK
  6.8). Off by default: whoever owns the connection (the supervisor) turns it on.
- `handshakeTimeout`: seconds to wait for the other side's `hello`, when a handshake is used.
- `flushTimeout`: seconds a last message (a `bye`) is given to leave before the connection is
  closed regardless.

Constants:

- `DEFAULT_MAX_IN_FLIGHT = 64`
- `DEFAULT_MAX_QUEUED_CALLS = 1024`
- `DEFAULT_MAX_INBOUND = 256`
- `DEFAULT_OUTBOUND_BUFFER = 256`
- `DEFAULT_OUTBOUND_BYTES = 16777216`
- `DEFAULT_INBOUND_BYTES = 33554432`
- `DEFAULT_MISSED_PINGS = 3`
- `DEFAULT_HANDSHAKE_TIMEOUT = 5.0`
- `DEFAULT_FLUSH_TIMEOUT = 2.0`

### RpcPeerOptions::__construct()

```php
public function __construct(
    public int $maxInFlight = self::DEFAULT_MAX_IN_FLIGHT,
    public int $maxQueuedCalls = self::DEFAULT_MAX_QUEUED_CALLS,
    public int $maxInbound = self::DEFAULT_MAX_INBOUND,
    public int $outboundBuffer = self::DEFAULT_OUTBOUND_BUFFER,
    public ?float $pingInterval = NULL,
    public int $missedPings = self::DEFAULT_MISSED_PINGS,
    public float $handshakeTimeout = self::DEFAULT_HANDSHAKE_TIMEOUT,
    public float $flushTimeout = self::DEFAULT_FLUSH_TIMEOUT,
    public int $outboundBytes = self::DEFAULT_OUTBOUND_BYTES,
    public int $inboundBytes = self::DEFAULT_INBOUND_BYTES,
)
```

- `@throws` InvalidArgumentException when a limit is not at least 1

### RpcPeerOptions::withHandshakeTimeout()

```php
public function withHandshakeTimeout(float $seconds): Raphp\Rpc\RpcPeerOptions
```

The same options with another handshake timeout (the supervisor gives the worker definition's).

- `@throws` InvalidArgumentException when it is not greater than 0

## RpcRequest

`final readonly class Raphp\Rpc\RpcRequest`

A call as middleware and handlers see it (FRAMEWORK 4.8). Immutable: the `with*()` methods
return a changed copy.

Some fields belong to one side only. `timeout` and `onProgress` are read when this process is
the caller; `progress` is what a handler uses when this process is the callee. `trace` follows
the call across both.

### RpcRequest::__construct()

```php
public function __construct(
    public string $method,
    public array $params = [],
    public ?string $trace = NULL,
    public ?float $timeout = NULL,
    public ?Closure $onProgress = NULL,
    public Raphp\Rpc\ProgressReporter $progress = new \Raphp\Rpc\NullProgressReporter(),
)
```

- `@param` array<array-key, mixed> $params
- `@param` float|null $timeout seconds the caller waits for the answer; null waits without limit
- `@param` (Closure(array<array-key, mixed>, string): void)|null $onProgress called by the caller for each progress event, with its params and method name; it runs on the connection's read loop, so it must be quick

### RpcRequest::withParams()

```php
public function withParams(array $params): Raphp\Rpc\RpcRequest
```

- `@param` array<array-key, mixed> $params

### RpcRequest::withTrace()

```php
public function withTrace(?string $trace): Raphp\Rpc\RpcRequest
```

### RpcRequest::withTimeout()

```php
public function withTimeout(?float $timeout): Raphp\Rpc\RpcRequest
```

## RpcResponse

`final readonly class Raphp\Rpc\RpcResponse`

The outcome of a call as middleware sees it: a result, or an error. Build it with
`self::success()` or `self::failure()`. Immutable.

### RpcResponse::success()

```php
public static function success(mixed $result = NULL): Raphp\Rpc\RpcResponse
```

### RpcResponse::failure()

```php
public static function failure(Raphp\Error\RpcException $error): Raphp\Rpc\RpcResponse
```

### RpcResponse::isFailure()

```php
public function isFailure(): bool
```
