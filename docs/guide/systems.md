# Linux, macOS and Windows

A program with no window (an HTTP server, a worker pool, a command-line tool) runs on Linux, macOS and Windows, and CI runs the PHP tests, the HTTP soak and the worker tests on all three. Windows of your own (the desktop UI) need Linux for now. Your code is the same on each system: what differs is underneath, and this page lists it so that nothing surprises you.

## At a glance

| | Linux | macOS | Windows |
|---|---|---|---|
| PHP extensions `pcntl` and `posix` | suggested; Raphp warns at start without them | suggested; Raphp warns at start without them | do not exist; Raphp works without them |
| A worker's channel to its master | a socket pair on descriptor 3 | a socket pair on descriptor 3 | a loopback connection with a one-time token |
| A worker whose master dies | ends: end of input and the kernel's parent-death signal | ends: end of input and a `kqueue` watch on the parent (`SIGTERM`) | ends: the master's job object closes and Windows ends it |
| Stopping a worker | `SIGTERM`, then `SIGKILL` after the grace | `SIGTERM`, then `SIGKILL` after the grace | ended at once (`TerminateProcess`); no grace to clean up in |
| A crashed worker is reported as | `killed by signal 9` | `killed by signal 9` | `exited with code 255` |
| Ctrl+C in the master | `SIGINT` | `SIGINT` | Ctrl+C and Ctrl+Break count as `SIGINT` |
| Several HTTP processes on one port | `SO_REUSEPORT` | one listener inherited by every process (`reusePort: true` is refused) | not yet: one process serves |
| Blobs (large payloads) | a sealed memory file on x86_64, a private temporary file elsewhere | a private temporary file | a private temporary file |
| Unix sockets (`unix://`) | yes | yes | no |
| The event loop's timer tick | about 1 ms | about 1 ms | 15.6 ms |

## Installing

`composer install` works the same on every system. `composer.json` requires the extensions every system has and only suggests `pcntl` and `posix`, which Windows does not have.

On Linux and macOS, install them: without `pcntl` the master cannot watch `SIGINT` and `SIGTERM`, so Ctrl+C or a stop ends it without its shutdown hooks; without `posix` a worker cannot check that its parent is its master. Raphp says so at start, as a warning in the log, for each one missing. On Windows nothing is lost: everything Raphp uses them for has a Windows way of its own (below).

## Workers

**The channel.** On Linux and macOS a worker gets its end of a socket pair on descriptor 3. Windows cannot hand a socket to a child that way, so the master listens on a loopback port and gives the worker the address and a one-time token in its environment (`RAPHP_CHANNEL`, `RAPHP_CHANNEL_TOKEN`); the worker connects and proves itself with the token, and the variables are removed before your code runs. A worker that does not connect within the definition's handshake timeout fails its start: on Windows a worker that hangs before its first line is reported as "could not start the worker", where Linux and macOS report that it "did not complete the handshake".

**When the master dies.** Workers never outlive their master. On Linux the kernel signals them (`SIGTERM`) and their channel ends; on macOS each worker watches its master with `kqueue` and sends itself `SIGTERM` when it ends, and its channel ends too; on Windows every worker belongs to the master's job object, and Windows ends them when the job closes with the master. On Windows there is no signal: a worker is ended at once, without a chance to clean up.

**Stopping and crashing.** Windows has no signals. `stop()` and `terminate()` end a worker with `TerminateProcess`, whose exit code is 255, and a handler for `SIGTERM` (`EventLoop::onSignal()`) is never called. Code that kills its own process (`posix_kill(getmypid(), SIGKILL)`) needs a fallback there: the examples use `exit(137)`.

**The parent check.** A worker started with `--parent-pid` checks that its parent is that process. Windows cannot tell a process's parent; there the channel's one-time token is the proof instead.

## HTTP

**Several processes on one port** ([Several HTTP processes on one port](http-processes.md)): Linux balances connections between listeners with `SO_REUSEPORT`; macOS accepts the option but gives every connection to one listener, so there the master listens once and every process accepts from that listener. Windows serves with one process for now.

**`localhost`** is the loopback on every system (`127.0.0.1`, then `::1`), and Raphp's resolver never asks a nameserver for it, even on Windows, whose hosts file leaves it out (F133). A hosts file that names it still decides.

**Listening ports.** On Windows a TCP listener takes its port exclusively (`SO_EXCLUSIVEADDRUSE`): another program cannot bind the same port and take its connections, as PHP's own listeners would let it (F131). Linux and macOS refuse such a bind already.

## Streams and back-pressure

A write waits while the reader does not keep up, on every system. Windows takes a whole non-blocking write of any size into its own memory while a socket's buffer is not full, so there Raphp hands a write over 64 KiB at a time (F132); the result is the same as on Linux and macOS.

Reading a pipe: Windows cannot read a pipe without blocking, so Raphp reads a command's output only once the event loop says there is something to read.

## Running commands

[Running Commands](processes.md) works the same on each system, with these differences on Windows:

- A command's input is given to it as a temporary file of yours only, deleted when the command ends, rather than through a pipe: PHP cannot write to a pipe there without blocking (F127).
- A command that leaves a background process holding its output (`sh -c 'sleep 60 &'`) keeps the run waiting until that process ends (F125, open).
- Many programs from the Unix world (Git's `sh`, the coreutils) need pipes for their standard streams, which is what Raphp gives them.

## Files and paths

- **Short names on Windows.** A path can come back in its short 8.3 form (`C:\Users\RUNNER~1\...`). Compare paths through `realpath()`, which gives the long form.
- **`/tmp` on macOS** is a link to `/private/tmp`; `realpath()` follows it.
- **Modes.** Windows has no Unix modes: Raphp's checks that a file or folder is yours alone (`0600`, `0700`) apply on Linux and macOS; on Windows the temporary folder is already your own.
- **Line ends.** The repository keeps LF line ends on every system (`.gitattributes`); text you read from other programs on Windows may end lines with CRLF.

## Memory

PHP on Windows gives an allocation of more than 2 MiB a whole multiple of 2 MiB (it cannot grow such a block in place). A string of 2 MiB and a few bytes counts as 4 MiB there, so the same program can show up to twice the memory for large strings (F129). The limits Raphp sets in bytes (the outbound byte budget, message limits) count the bytes, not what PHP charges for them.

## Timers

Timers fire on the system's tick: about 1 ms on Linux and macOS, 15.6 ms on Windows. A `delay(0.001)` on Windows waits about 15 ms. Raphp does not raise Windows's timer resolution (`timeBeginPeriod`), which costs every program on the machine battery. Shared CI machines can be coarser still: GitHub's macOS runner was measured firing a 10 ms timer 21 times a second (F128), so tests that measure how promptly a timer fires are in the `timing` group, which reports rather than fails there.

## Window programs

Windows of your own, and the shim that draws them, need Linux on Wayland or X11 for now. What Windows and macOS would need is written up in `docs/PLATFORMS.md`.
