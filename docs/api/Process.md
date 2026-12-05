# `Raphp\Process`

Generated from the code; do not edit by hand ([index](README.md)).

## Channel

`final readonly class Raphp\Process\Channel`

The two ends of one connection between a master and a worker, as stream resources. Both are
close-on-exec: only the end that is explicitly handed to a child reaches it.

### Channel::__construct()

```php
public function __construct(public mixed $parent, public mixed $child)
```

- `@param` resource $parent the master's end
- `@param` resource $child the end the worker gets as descriptor 3

## ChannelFactory

`final class Raphp\Process\ChannelFactory`

The only place that creates the socket pairs between processes (FRAMEWORK 5.1, 6.2).

`socket_create_pair()` with `SOCK_CLOEXEC`, never `stream_socket_pair()`: without the flag a
worker inherits every other end that exists in the master, and then never sees end of input
when the master goes away (findings F1, P0.2). Every descriptor Raphp creates for IPC passes
through here.

Where a socket pair cannot be handed to a worker (Windows: PHP gives a child only its standard streams), the channel
is a loopback connection the worker makes back to the master (`LoopbackChannel`, plan P10.13). On macOS, which
has no `SOCK_CLOEXEC`, the pair is made without it: `ProcessSpawner` marks every descriptor close-on-exec just
before each start anyway (R17), and PHP starts no threads that could start a process in between.

### ChannelFactory::__construct()

```php
public function __construct(private readonly ?bool $loopback = NULL)
```

- `@param` ?bool $loopback a loopback connection instead of a socket pair; by default on Windows only (tests force it)

### ChannelFactory::usesLoopback()

```php
public function usesLoopback(): bool
```

### ChannelFactory::createLoopback()

```php
public function createLoopback(): Raphp\Process\LoopbackChannel
```

- `@throws` SpawnException when no loopback port can be opened

### ChannelFactory::create()

```php
public function create(): Raphp\Process\Channel
```

- `@throws` SpawnException when ext-sockets or the close-on-exec flag is missing, or the pair cannot be made

## CommandException

`class Raphp\Process\CommandException` extends `RuntimeException`

An application command could not be run, or was stopped (see `ProcessRunner`). Not about worker
processes: those fail with `SpawnException`.

## CommandOutputLimitException

`final class Raphp\Process\CommandOutputLimitException` extends `Raphp\Process\CommandException`

The command wrote more output than the limit allows, and was stopped.

## CommandTimeoutException

`final class Raphp\Process\CommandTimeoutException` extends `Raphp\Process\CommandException`

The command ran longer than the time it was given, and was stopped.

## ExitStatus

`final readonly class Raphp\Process\ExitStatus`

How a worker process ended: it exited with a code, or a signal ended it.

### ExitStatus::exited()

```php
public static function exited(int $code): Raphp\Process\ExitStatus
```

### ExitStatus::signaled()

```php
public static function signaled(int $signal): Raphp\Process\ExitStatus
```

### ExitStatus::isSuccess()

```php
public function isSuccess(): bool
```

### ExitStatus::describe()

```php
public function describe(): string
```

## InheritedChannel

`final class Raphp\Process\InheritedChannel`

The worker's side of the channel: the socket its master handed over as descriptor 3, or, when the master said so
in the environment (Windows, `LoopbackChannel`), a loopback connection to the master that starts with the
one-time token.

### InheritedChannel::open()

```php
public function open(int $descriptor = 3): Raphp\Ipc\Transport\StreamTransport
```

Opens descriptor 3 as a `StreamTransport`. PHP duplicates the descriptor, so the
original stays open in this process until it ends.

- `@throws` SpawnException when there is no descriptor 3, or it is not a socket: this process was not started by a Raphp master

## LoopbackChannel

`final class Raphp\Process\LoopbackChannel`

The worker channel where a socket pair cannot be handed over (Windows, plan P10.13): the master listens on a
loopback port; the worker, told the address and a one-time token in its environment
(`self::ADDRESS_VARIABLE`, `self::TOKEN_VARIABLE`), connects and sends the token first. A connection
without the right token is closed and the master keeps waiting. The token is 32 random bytes, never on a command
line (which other users can list), and the listener closes once its worker is connected.

Constants:

- `ADDRESS_VARIABLE = 'RAPHP_CHANNEL'`
- `TOKEN_VARIABLE = 'RAPHP_CHANNEL_TOKEN'`

### LoopbackChannel::open()

```php
public static function open(): Raphp\Process\LoopbackChannel
```

- `@throws` SpawnException when no loopback port can be opened

### LoopbackChannel::environment()

```php
public function environment(): array
```

- `@return` array<string, string> the environment the worker needs to connect

### LoopbackChannel::accept()

```php
public function accept(Closure $alive, float $timeout = 10.0): Raphp\Ipc\Transport\StreamTransport
```

Waits for the worker to connect with the token.

- `@param` \Closure(): bool $alive false once the worker has ended: there is nothing to wait for then
- `@throws` SpawnException when the worker ends first or does not connect within `$timeout` seconds

### LoopbackChannel::close()

```php
public function close(): void
```

## OrphanGuard

`final readonly class Raphp\Process\OrphanGuard`

What a worker does first so it cannot outlive its master (FRAMEWORK 5.6): ask the kernel for
a signal when the parent dies, then check that the parent is still the one that started it.
The check closes the startup race in which the master died before the request was made, and
the signal would then never come. On Windows the master's job object and the channel's one-time token do both
jobs, and the check always passes.

Constants:

- `EXIT_PARENT_MISMATCH = 4`: The exit code of a worker whose parent is not the master that started it.

### OrphanGuard::__construct()

```php
public function __construct(
    private ?Raphp\Runtime\Libc\ParentDeathSignal $signal = new \Raphp\Runtime\Libc\ParentDeathSignal(),
)
```

- `@param` ParentDeathSignal|null $signal null skips the kernel request (for tests that must show what happens without it); the parent check still runs

### OrphanGuard::protect()

```php
public function protect(int $expectedParentPid): bool
```

- `@param` int $expectedParentPid the pid the master put on the command line
- `@return` bool false when the parent is not the expected one: the worker must exit
- `@throws` LibcException when the signal cannot be requested

## OutputStream

`enum Raphp\Process\OutputStream`: `string`

Cases:

- `Stdout = 'stdout'`
- `Stderr = 'stderr'`

## ProcessResult

`final readonly class Raphp\Process\ProcessResult`

What a finished command left behind.

### ProcessResult::__construct()

```php
public function __construct(
    public int $exitCode,
    public string $stdout,
    public string $stderr,
    public float $seconds,
    public bool $outputComplete = true,
    public bool $stopped = false,
)
```

- `@param` int $exitCode the command's exit code; by shell convention 128 + n means it was ended by signal n
- `@param` string $stdout empty when output was not captured
- `@param` string $stderr empty when output was not captured
- `@param` float $seconds how long it ran
- `@param` bool $outputComplete false when something kept the output pipes open after the command ended (a background process it started), so the output may be missing its tail
- `@param` bool $stopped true when `ProcessRunner::stopAll()` ended it

### ProcessResult::succeeded()

```php
public function succeeded(): bool
```

## ProcessRunner

`final class Raphp\Process\ProcessRunner`

Runs the commands an application needs (`git`, `tar`, a converter), on Raphp's own process code (FRAMEWORK
5.1; plan P10.10, over amphp/process before). It is **not** how Raphp starts its own workers: those go through
`ProcessSpawner` only (decision D18), because a worker needs a channel, a death signal and a
supervisor, none of which a command has.

- **No shell.** A command is a list: the program and its arguments, each passed as it is. Nothing is
  split, expanded or quoted. A missing program is reported by name before anything starts.
- **Its own session.** Each command runs under `setsid`, as the leader of a new process group, so that
  stopping it stops everything it started. Without that, signalling a command that runs children (a
  shell script, `make`) would leave them running (finding F53). A command is also no longer in the
  terminal's process group: Ctrl-C does not reach it, and the application decides what to do (cancel
  the call, or `self::stopAll()`).
- **Output** is read from both streams at once, so a command that writes a lot to one cannot block on
  the other. It can be captured (bounded: more than `maxOutputBytes` per stream stops the command),
  passed to a callback as it arrives, or both.
- **Stopping.** Cancellation, a timeout, too much output, a failing callback or `self::stopAll()`
  send SIGTERM to the whole group, wait up to `terminateGrace` seconds for it to empty, then SIGKILL.
- **Descriptors.** The command gets only descriptors 0 to 2: every other one the master has open is
  replaced by `/dev/null` in the command, so it cannot inherit the master's sockets (R17).

Commands are not tied to the master's life: if the master is killed outright (SIGKILL) a running
command keeps running. Call `self::stopAll()` from a shutdown hook for an orderly end.

Constants:

- `DEFAULT_MAX_OUTPUT_BYTES = 16777216`: Output kept per stream before the command is stopped (my number: unmeasured).
- `DEFAULT_TERMINATE_GRACE = 2.0`
- `DEFAULT_OUTPUT_GRACE = 1.0`: Seconds the output pipes are given to close after the command has ended.

### ProcessRunner::__construct()

```php
public function __construct(
    private readonly int $maxOutputBytes = self::DEFAULT_MAX_OUTPUT_BYTES,
    private readonly float $terminateGrace = self::DEFAULT_TERMINATE_GRACE,
    private readonly float $outputGrace = self::DEFAULT_OUTPUT_GRACE,
)
```

- `@param` int $maxOutputBytes captured output allowed per stream
- `@param` float $terminateGrace seconds a group has to end after SIGTERM before SIGKILL
- `@param` float $outputGrace seconds the output pipes have to close after the command ended
- `@throws` InvalidArgumentException when a value is not usable

### ProcessRunner::run()

```php
public function run(
    array $command,
    ?Raphp\Async\Cancellation $cancellation = NULL,
    ?string $workingDirectory = NULL,
    array $environment = [],
    ?string $input = NULL,
    ?float $timeout = NULL,
    bool $captureOutput = true,
    ?Closure $onOutput = NULL,
): Raphp\Process\ProcessResult
```

Runs a command to its end and returns what it left behind. A non-zero exit code is a result, not
an exception.

- `@param` list<string> $command the program and its arguments
- `@param` string|null $workingDirectory where it runs; this process's directory when null
- `@param` array<string, string> $environment added to (and overriding) this process's environment
- `@param` string|null $input written to the command's standard input, which is then closed; with null it is closed at once
- `@param` float|null $timeout seconds after which the command is stopped
- `@param` bool $captureOutput keep the output in the result; when false only the callback sees it
- `@param` (Closure(OutputStream, string): void)|null $onOutput called with each piece of output as it arrives; if it throws, the command is stopped and the exception is rethrown
- `@throws` InvalidArgumentException when the arguments are not usable
- `@throws` CommandException when the command cannot be found or started
- `@throws` CommandTimeoutException when it took longer than `$timeout`
- `@throws` CommandOutputLimitException when it wrote more than the limit
- `@throws` CancelledException when `$cancellation` was triggered; the command has been stopped

### ProcessRunner::stopAll()

```php
public function stopAll(?float $grace = NULL): void
```

Stops every command that is running: SIGTERM to each group, up to `$grace` seconds for it to
empty (the runner's `terminateGrace` when null), then SIGKILL. The calls of `self::run()` that
were waiting for them return, with `ProcessResult::$stopped` set. Meant for shutdown hooks.

### ProcessRunner::runningCount()

```php
public function runningCount(): int
```

How many commands are running now.

## ProcessSpawner

`final readonly class Raphp\Process\ProcessSpawner`

Starts worker processes (FRAMEWORK 5.1). This is the only code allowed to call `proc_open`.

- **An array command, never a string** (finding F2): the worker is then the master's own child,
  not a child of `/bin/sh`, so the kernel's parent-death signal is tied to the right process.
  `amphp/process` was not used because it wraps every command in a shell script and takes
  descriptor 3 for itself (F18, D18).
- **The channel is descriptor 3**, from `ChannelFactory`; the master closes its copy of the
  worker's end right after the process starts, so end of input reaches the worker when the
  master goes away. On Windows, where a child gets only its standard streams, the worker connects
  back to the master over loopback with a one-time token instead (`LoopbackChannel`, P10.13).
- **Descriptors 0 to 2:** stdin is the null device; stdout and stderr are pipes that are read
  from the start to the end of the process (`OutputCapture`).
- **Nothing else is inherited** (R17, D51): just before the start, every descriptor of the master from 3 up is
  marked close-on-exec (`DescriptorGuard`), so the worker has only what the call below names.
- **The command line** gets `--role=worker`, `--name=<name>` and `--parent-pid=<this pid>`, which
  the worker passes to `OrphanGuard`.

### ProcessSpawner::__construct()

```php
public function __construct(
    private Raphp\Process\ChannelFactory $channels,
    private Psr\Log\LoggerInterface $logger,
    private Raphp\Runtime\Libc\DescriptorGuard $descriptors = new \Raphp\Runtime\Libc\DescriptorGuard(),
)
```

### ProcessSpawner::spawn()

```php
public function spawn(Raphp\Process\WorkerSpec $spec): Raphp\Process\WorkerHandle
```

- `@throws` SpawnException when the channel cannot be made, descriptors cannot be kept from the worker (no FFI or libc), or the process cannot be started

## SelfCommand

`final readonly class Raphp\Process\SelfCommand`

The command that starts another copy of this very program (FRAMEWORK 5.1, decision D19).

The executable is the running program as the system names it (`/proc/self/exe` on Linux, the system call on macOS
and Windows: `Internal\ExecutablePath`), because `PHP_BINARY` is empty inside a phpmicro binary. In a
standalone binary that executable is the whole program; under a plain PHP it is only the interpreter, so the entry
script has to be named as well.

### SelfCommand::__construct()

```php
public function __construct(private ?string $selfExecutable = NULL, private string $sapi = Raphp\Process\PHP_SAPI)
```

### SelfCommand::resolve()

```php
public function resolve(?string $entryScript = NULL): array
```

- `@param` string|null $entryScript the script to run; needed unless this is a standalone binary
- `@return` list<string> the executable and the fixed arguments, ready for a command array
- `@throws` SpawnException when the executable cannot be found or a script is needed and not given

## SpawnException

`final class Raphp\Process\SpawnException` extends `Raphp\Error\RaphpException`

A worker could not be started, or a process-level prerequisite is missing (an extension, a
socket flag, the inherited channel). It is a local failure, never sent over IPC.

## WorkerHandle

`final class Raphp\Process\WorkerHandle`

A running worker process, as its master sees it: the channel to it, its output, and the means
to signal it and to learn how it ended.

**Reaping (risk R18).** The exit status is collected with `proc_get_status`, which reaps the
process (no zombie is left) and reports a code or a signal. This class is the only thing that
collects it; nothing else may call `pcntl_waitpid` on a worker, because the status would then
be lost. `self::waitForExit()` polls, quickly at first and then every 50 ms at most, and
returns once the process is reaped and its output has been read to the end (or, if some other
process still holds the pipes, after a short grace).

### WorkerHandle::isRunning()

```php
public function isRunning(): bool
```

Whether the process is still running.

### WorkerHandle::exitStatus()

```php
public function exitStatus(): ?Raphp\Process\ExitStatus
```

How the process ended, or null while it runs or before anyone has looked.

### WorkerHandle::signal()

```php
public function signal(int $signal): bool
```

Sends a signal. Returns false when the process is already gone.

### WorkerHandle::terminate()

```php
public function terminate(): bool
```

Asks the worker to end (SIGTERM). Windows has no signals: there the process is ended at once
(`TerminateProcess`), so a worker is asked with `bye` first (`\Raphp\Supervisor\Supervisor`).

### WorkerHandle::kill()

```php
public function kill(): bool
```

Ends the worker at once (SIGKILL). It cannot be caught or ignored.

### WorkerHandle::stop()

```php
public function stop(float $grace = 5.0): Raphp\Process\ExitStatus
```

Ends the worker: SIGTERM, then SIGKILL if it is still running after the grace time.

- `@param` float $grace seconds a worker gets to end after SIGTERM

### WorkerHandle::waitForExit()

```php
public function waitForExit(?Raphp\Async\Cancellation $cancellation = NULL): Raphp\Process\ExitStatus
```

Waits until the process has ended and been reaped, and its output has been read.

- `@throws` CancelledException when the cancellation is tripped first

### WorkerHandle::output()

```php
public function output(string $stream = 'stdout'): string
```

The last bytes the worker wrote to the given stream (`stdout` or `stderr`).

### WorkerHandle::close()

```php
public function close(): void
```

Closes the channel and the output pipes. It does not signal the process: use `self::stop()`
for that. Closing the channel is what tells a worker its master is done with it.

## WorkerSpec

`final readonly class Raphp\Process\WorkerSpec`

What to start for one worker (FRAMEWORK 5.1, 5.2).

`command` is the program and its fixed arguments, for example from `SelfCommand`; the
spawner appends `--role=worker`, `--name=<name>` and `--parent-pid=<pid>` itself.

Constants:

- `NAME_PATTERN = '/\\A[A-Za-z][A-Za-z0-9_-]{0,63}\\z/'`

### WorkerSpec::__construct()

```php
public function __construct(
    public string $name,
    public array $command,
    public array $environment = [],
    public ?string $cwd = NULL,
    public bool $armDeathSignal = true,
    public ?int $parentPid = NULL,
    public array $extraArguments = [],
    public array $inherit = [],
    public float $connectTimeout = 10.0,
)
```

- `@param` list<string> $command the executable first, then its fixed arguments; never a single string for a shell
- `@param` array<string, string> $environment added to this process's environment for the worker
- `@param` list<string> $extraArguments appended after the standard ones (the worker's own flags)
- `@param` array<int, resource> $inherit more descriptors the worker gets, by number (4 and up: 0 to 3 are taken), such as a listening socket shared by HTTP processes (P10.5)
- `@param` bool $armDeathSignal false adds `--no-pdeathsig`, so the worker does not ask the kernel to signal it when the master dies: for tests that must show the other safeguard
- `@param` int|null $parentPid the pid told to the worker as its parent; this process unless a test says otherwise
- `@param` float $connectTimeout seconds the worker has to connect, where it connects to its master rather than being handed a socket (Windows, `LoopbackChannel`); the supervisor gives its handshake timeout
- `@throws` InvalidArgumentException when the name is not usable, the command is empty or the connect timeout is not positive
