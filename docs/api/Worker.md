# `Raphp\Worker`

Generated from the code; do not edit by hand ([index](README.md)).

## WorkerArguments

`final readonly class Raphp\Worker\WorkerArguments`

The command line a worker is started with (FRAMEWORK 5.1): `--role=worker`, `--name=<name>` and
`--parent-pid=<pid>`, which `\Raphp\Process\ProcessSpawner` adds, and `--no-pdeathsig`, which
a test may add. Everything else is the application's own: `--flag` and `--option=value` arguments
go to `self::$options`, anything that does not start with `--` to `self::$positional`.

### WorkerArguments::__construct()

```php
public function __construct(
    public string $name,
    public int $parentPid,
    public bool $armDeathSignal = true,
    public array $options = [],
    public array $positional = [],
)
```

- `@param` array<string, string> $options the application's own `--name=value` options (a flag has the value "1")
- `@param` list<string> $positional

### WorkerArguments::isWorker()

```php
public static function isWorker(array $argv): bool
```

Whether this command line asks for the worker role, by the same rule as `self::parse()` (the last
`--role=` wins). What an application's one entry point checks first (a phar, a standalone binary: P6.2, P6.4):
the supervisor starts workers as the same program again, with `--role=worker`.

- `@param` list<string> $argv as PHP gives it: the script first, then the arguments

### WorkerArguments::parse()

```php
public static function parse(array $argv): Raphp\Worker\WorkerArguments
```

- `@param` list<string> $argv as PHP gives it: the script first, then the arguments
- `@throws` InvalidArgumentException when this is not a worker command line, with a message fit to print

## WorkerRuntime

`final readonly class Raphp\Worker\WorkerRuntime`

What a worker process does from start to end (FRAMEWORK 3.4, 5.1, 5.6). Call `self::run()` from
the worker's entry script and exit with what it returns.

1. **Protect itself from outliving the master:** ask the kernel for a signal when the master dies,
   and check that the master is still the parent. Without ext-ffi or libc it refuses to run.
2. **Leave Ctrl-C to the master.** A terminal sends SIGINT to the whole process group, workers
   included; a worker that died of it would look like a crash and be restarted. The master ends
   its workers in order instead (`bye`).
3. **Install no SIGTERM handler.** The default action ends the process even when its event loop is
   busy; a handler of the loop would not run then (finding F43), and nobody would be left to send
   SIGKILL after the master's death.
4. **Open the channel** (descriptor 3), say `hello`, wait for the master's (the peer's handshake timeout applies: 5 s unless the options say otherwise), and serve calls.
5. **End when the master does:** at end of input or on `bye`, with code 0.

Exit codes: 0 an orderly end; 1 a failure (no hello from the master, a protocol error); 3 no
channel on descriptor 3; 4 the parent is not the master that started it; 5 the parent-death signal
could not be armed.

Constants:

- `EXIT_OK = 0`
- `EXIT_FAILURE = 1`
- `EXIT_NO_CHANNEL = 3`
- `EXIT_PARENT_MISMATCH = 4`
- `EXIT_NO_GUARD = 5`

### WorkerRuntime::__construct()

```php
public function __construct(
    private Psr\Log\LoggerInterface $logger,
    private Raphp\Rpc\RpcPeerOptions $options = new \Raphp\Rpc\RpcPeerOptions(),
    private Raphp\Runtime\Libc\ParentDeathSignal $deathSignal = new \Raphp\Runtime\Libc\ParentDeathSignal(),
    private Raphp\Process\InheritedChannel $channel = new \Raphp\Process\InheritedChannel(),
    private Raphp\Ipc\Codec\Codec $codec = new \Raphp\Ipc\Codec\JsonLineCodec(),
    private Raphp\Ipc\Message\EnvelopeReader $reader = new \Raphp\Ipc\Message\EnvelopeReader(),
)
```

### WorkerRuntime::run()

```php
public function run(
    Raphp\Worker\WorkerArguments $arguments,
    Raphp\Rpc\RpcHandler $handler,
    ?Closure $onConnected = NULL,
): int
```

Runs the worker until its master ends the connection, and returns the exit code.

- `@param` RpcHandler $handler answers the calls of the master, usually a `\Raphp\Rpc\HandlerRegistry`
- `@param` ?\Closure(RpcPeer): void $onConnected called once the handshake is done, with the connection to the master (for calls to it: an HTTP process relays through it, P10.5)
