# The Event Loop

Every Raphp process runs one event loop on one thread. Your code runs in fibers on that loop. This page shows how async code looks, what "blocking" means, and how to find a call that blocks.

## Introduction

The loop is [Revolt](https://revolt.run). The async tools on top of it (futures, `async()`, `delay()`, cancellations) are Raphp's own, in `Raphp\Async`; they follow the design of [Amp](https://amphp.org) v3, whose names and methods they keep. Raphp adds no loop of its own: `Kernel::run()` starts Revolt's loop and runs your main closure in a fiber.

When code in a fiber waits for something (a timer, a socket, an HTTP response, a worker's answer), the fiber is suspended and the loop runs other fibers until the wait is over. That is how one process serves many connections at once. It also means one rule: **never make the whole process wait**.

## Writing async code

Async code in Raphp looks like ordinary code. There is no `await` keyword and no promise chain: a call that waits suspends the current fiber and returns its result when it is ready.

```php
<?php

declare(strict_types=1);

use Raphp\Core\Kernel;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;

use function Raphp\Async\async;
use function Raphp\Async\delay;
use function Raphp\Async\await;

require __DIR__ . '/../../vendor/autoload.php';

$kernel = new Kernel((new LoggerFactory())->create(LogLevel::Info));

exit($kernel->run(static function (): void {
    $started = hrtime(true);

    $slow = async(static function (): string {
        delay(1.0);               // suspends this fiber for one second
        return 'slow';
    });
    $fast = async(static function (): string {
        delay(0.5);
        return 'fast';
    });

    echo "both started\n";
    [$a, $b] = await([$slow, $fast]);   // waits for both
    printf("%s and %s after %.1f s\n", $a, $b, (hrtime(true) - $started) / 1e9);
}));
```

```
both started
slow and fast after 1.0 s
```

The two waits overlapped: one second in total, not one and a half.

| Tool | What it does |
|---|---|
| `Raphp\Async\delay($seconds)` | waits without blocking; the replacement for `sleep()` |
| `Raphp\Async\async($closure)` | runs the closure in a new fiber and returns a `Future` at once |
| `$future->await()` | suspends until that future has its value (or throws its exception) |
| `Raphp\Async\await([...])` | waits for all; `awaitFirst()` and `awaitAny()` also exist |
| `Raphp\Async\Cancellation` | passed to a wait to stop it early; `TimeoutCancellation` and `DeferredCancellation` make one |
| `Revolt\EventLoop::repeat()`, `delay()`, `cancel()` | timers that call a callback |

Raphp's own services wait the same way: `HttpClient::request()`, `Supervisor::call()`, `ProcessRunner::run()` and `Filesystem::read()` all suspend the calling fiber and return the result.

### Coming from Amp

`Raphp\Async` replaced Amp's core after 0.1.0 (plan P10.2). The classes and functions have the same names and methods, so code written for Amp changes only its imports:

| Amp | Raphp |
|---|---|
| `Amp\Future`, `Amp\DeferredFuture` | `Raphp\Async\Future`, `Raphp\Async\DeferredFuture` |
| `Amp\async()`, `Amp\delay()` | `Raphp\Async\async()`, `Raphp\Async\delay()` |
| `Amp\Future\await()`, `awaitAll()`, `awaitFirst()`, `awaitAny()`, `awaitAnyN()` | `Raphp\Async\await()` and the rest, same names |
| `Amp\Cancellation`, `CancelledException`, `TimeoutCancellation`, `DeferredCancellation`, `CompositeCancellation`, `NullCancellation`, `SignalCancellation` | the same names under `Raphp\Async` |

Raphp's methods take Raphp's cancellations: passing an `Amp\TimeoutCancellation` to `Supervisor::call()` is now a type error. The other way works: while Raphp still uses some Amp packages, Raphp's cancellations and `CancelledException` are also Amp's, so they can be passed to Amp's own functions, and an Amp `catch (CancelledException)` still catches them. An RPC method that declares an `Amp\Cancellation` parameter keeps working.

Two small differences: `async()` is typed for a closure without parameters (pass what it needs by `use`; arguments after the closure still work), and `Future::iterate()` reads a generator whole before waiting.

> **Note:** a fiber started with `async()` and never awaited still runs, but an exception it throws goes to the loop's error handler, and the kernel stops the program with code 1. For fire-and-forget work, use [Background Tasks](background-tasks.md), which log failures instead.

## What blocking means

A **blocking call** waits without suspending its fiber: `sleep()`, `file_get_contents()`, `exec()`, `curl_exec()`, a long loop. While it runs, nothing else in the process runs: no timer, no other request, no signal handling, no reply to a worker's heartbeat. In a window application, the window freezes.

| Instead of | Use |
|---|---|
| `sleep()`, `usleep()` | `Raphp\Async\delay()` |
| `file_get_contents()`, `file_put_contents()`, `scandir()` | `Filesystem` ([Files and Paths](filesystem.md)) |
| `exec()`, `shell_exec()`, `proc_open()` | `ProcessRunner` ([Running Commands](processes.md)) |
| `curl_exec()`, `file_get_contents('http://...')` | `HttpClient` ([HTTP Client](http-client.md)) |
| `fsockopen()`, `stream_socket_client()`, `gethostbyname()` | `Network` ([Sockets, DNS and TLS](networking.md)) |
| `password_hash()`, a big sort, image work, any long computation | a worker ([Calling Workers](calling-workers.md)) |
| `fgets(STDIN)`, `readline()` | `Amp\ByteStream\getStdin()` with `LineReader` |

[Blocking Calls](../BLOCKING_CALLS.md) lists the usual blocking calls, how long each stalled the loop when measured, and its replacement.

A short blocking call is not a disaster: reading a small configuration file at start, before `run()`, is fine. What matters is anything that can take more than a few milliseconds while the loop serves others.

> **Note:** a worker has its own loop, and blocking it has a price too. The master pings a worker after 2 seconds of silence and declares it dead after three silent intervals. Long work in a worker should give its loop a turn now and then, with `Raphp\Async\delay(0)`, as the [first application](first-application.md#step-3-move-slow-work-into-a-worker) does.

## Detecting a stall

Raphp has no built-in stall detector. This timer is one: it should run every millisecond, and it complains when it did not.

```php
<?php

declare(strict_types=1);

use Raphp\Core\Kernel;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Revolt\EventLoop;

use function Raphp\Async\delay;

require __DIR__ . '/../../vendor/autoload.php';

$kernel = new Kernel((new LoggerFactory())->create(LogLevel::Info));

exit($kernel->run(static function (): void {
    $last = hrtime(true);
    $watch = EventLoop::repeat(0.001, static function () use (&$last): void {
        $now = hrtime(true);
        if (($now - $last) / 1e6 > 20) {                       // longer than 20 ms
            error_log(sprintf('the event loop was blocked for %.0f ms', ($now - $last) / 1e6));
        }
        $last = $now;
    });

    echo "delay(0.1)\n";
    delay(0.1);                 // the loop keeps running: nothing is printed
    echo "usleep(100_000)\n";
    usleep(100_000);            // blocks the whole process
    delay(0.01);                // let the timer run once more

    EventLoop::cancel($watch);
}));
```

```
delay(0.1)
usleep(100_000)
the event loop was blocked for 100 ms
```

It tells you that something blocked and for how long, not what. Run the suspect code alone to find it. `php tools/bench/blocking.php` measures the common calls the same way.

To stop blocking calls from entering your code at all, ban them with PHPStan; [Blocking Calls](../BLOCKING_CALLS.md#how-to-find-them-in-your-own-code) shows the configuration.

## Faster loop drivers

Revolt picks a driver the first time the loop is used: ext-uv, else ext-ev, else ext-event, else its own `stream_select` driver. Installing one of these extensions is enough; behaviour does not change, only speed. `Raphp\Runtime\Accelerators::current()->summary()` reports which one a process uses.

## See also

- [Application Lifecycle](lifecycle.md): what `Kernel::run()` does around your code.
- [Masters and Workers](masters-and-workers.md): where long work goes.
