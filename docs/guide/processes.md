# Running Commands

`Raphp\Process\ProcessRunner` runs an outside command (`git`, `tar`, a converter) and waits for it without blocking the
event loop. Use it instead of `exec()`, `shell_exec()` or `proc_open()`. It is not how workers are started; for those,
see [defining workers](workers.md).

## Running a command

```php
<?php

declare(strict_types=1);

use Raphp\Process\ProcessRunner;

require __DIR__ . '/../../vendor/autoload.php';

$runner = new ProcessRunner(maxOutputBytes: 1024 * 1024);

$result = $runner->run(['git', '--version']);
echo "exit {$result->exitCode}, ok: ", var_export($result->succeeded(), true), ", stdout: {$result->stdout}";
// exit 0, ok: true, stdout: git version 2.56.1
```

**A command is a list**: the program, then each argument as it is. No shell is involved, so nothing is split, expanded
or quoted, and a file name with spaces is safe. A string instead of a list is a `TypeError`. If you need shell
features (pipes, `*`), run `['sh', '-c', '...']` yourself and quote with `escapeshellarg()`.

The program is looked up in `PATH`. A missing one is reported before anything starts.

## Reading the result

[`ProcessRunner::run()`](../api/Process.md#processrunnerrun) returns a [`ProcessResult`](../api/Process.md#processresult):

| Property | Meaning |
|---|---|
| `exitCode` | the exit code; 128 + n when signal n ended it (143 for SIGTERM) |
| `stdout`, `stderr` | the captured output, empty when output was not captured |
| `seconds` | how long it ran |
| `stopped` | true when `stopAll()` ended it |
| `outputComplete` | false when something kept the output pipes open after the command ended, so the tail may be missing |

`succeeded()` is true for exit code 0 when the command was not stopped. **A non-zero exit code is a result, not an
exception:**

```php
$result = $runner->run(['sh', '-c', 'echo "$GREETING" >&2; exit 3'], environment: ['GREETING' => 'hi there']);
echo "exit {$result->exitCode}, ok: ", var_export($result->succeeded(), true), ", stderr: {$result->stderr}";
// exit 3, ok: false, stderr: hi there
```

## Input, environment and working directory

```php
$result = $runner->run(['tr', 'a-z', 'A-Z'], input: "shout\n");
echo $result->stdout;                                     // SHOUT

$result = $runner->run(['pwd'], workingDirectory: '/tmp');
echo $result->stdout;                                     // /tmp
```

- `input` is written to the command's standard input, which is then closed. Without it, stdin is closed at once.
- `environment` is added to this process's environment, and overrides variables of the same name.
- `workingDirectory` must exist, or `run()` throws `CommandException`.

## Streaming output

Pass `onOutput` to see output as it arrives, for example to show progress or to log a long build. With
`captureOutput: false` the result keeps nothing:

```php
use Raphp\Process\OutputStream;

$runner->run(
    ['sh', '-c', 'echo one; sleep 0.1; echo two >&2'],
    captureOutput: false,
    onOutput: static function (OutputStream $stream, string $chunk): void {
        echo "[{$stream->value}] {$chunk}";
    },
);
// [stdout] one
// [stderr] two
```

A chunk is whatever the pipe delivered, not a line. To get lines, feed the chunks to a `Raphp\Stream\LineBuffer`. If
the callback throws, the command is stopped and the exception is rethrown by `run()`.

Both streams are read at the same time, so a command that writes a lot to one never blocks on the other.

## Timeouts and cancellation

```php
use Raphp\Async\DeferredCancellation;

$runner->run(['sleep', '10'], timeout: 0.5);
// CommandTimeoutException: sleep did not finish within 0.5 seconds and was stopped

$cancel = new DeferredCancellation();
$runner->run(['sleep', '5'], $cancel->getCancellation());   // Raphp\Async\CancelledException once $cancel->cancel() is called
```

Stopping a command sends SIGTERM to it and to everything it started, then SIGKILL after `terminateGrace` seconds
(2 by default, set in the constructor). Each command runs in its own session for this reason. It also means Ctrl-C in
your terminal does not reach it: your application decides.

## Output limits

Captured output is kept up to `maxOutputBytes` per stream (16 MiB by default). Past that the command is stopped:

```php
$runner->run(['yes']);
// CommandOutputLimitException: yes wrote more than 1048576 bytes to stdout and was stopped
```

Set the limit in the constructor. When you only stream output with `captureOutput: false`, nothing is kept.

## Errors

| Exception | When |
|---|---|
| `Raphp\Process\CommandException` | the command cannot start: `cannot run no-such-program: no such executable (searched PATH)` |
| `Raphp\Process\CommandTimeoutException` | it ran past `timeout` and was stopped |
| `Raphp\Process\CommandOutputLimitException` | it wrote more than `maxOutputBytes` to one stream and was stopped |
| `Raphp\Async\CancelledException` | your cancellation was triggered; the command has been stopped |
| `InvalidArgumentException` | the command is not a list of strings, a part holds a NUL byte, the program name is empty, or `timeout` is not above 0 |

The timeout and output-limit exceptions extend `CommandException`.

## Stopping commands at shutdown

Commands do not end with your process when it is killed outright. For an orderly end, stop them from a shutdown hook:

```php
$kernel->onShutdown(static fn() => $runner->stopAll(), 'commands');
```

`stopAll()` stops every running command. The `run()` calls that waited for them return a result with `stopped` set to
true and `succeeded()` false. `runningCount()` tells how many are running. See [lifecycle](lifecycle.md) for shutdown
hooks.

> **Note:** starting a command still blocks the loop for the fork, a few milliseconds. Do not start hundreds in a
> tight loop.
