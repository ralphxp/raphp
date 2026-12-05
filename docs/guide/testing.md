# Testing

Raphp applications are tested with PHPUnit, in one process, against real things: the real event loop, real worker
processes, a real HTTP server on loopback, and the real shim without a screen. This page shows each kind of test.

## Setting up PHPUnit

The repository already has PHPUnit (in `vendor/`) and a `phpunit.xml`, so there is nothing to install. Put an
application's tests in a `tests/` folder inside it. The samples on this page test `apps/counter`:

```
apps/counter/
├── main.php              the window program of Windows and Screens, with the worker check at the top
├── worker.php            serves App\CountService, required by main.php in a worker
├── src/
│   ├── CounterScreen.php, CounterState.php   from Windows and Screens
│   └── CountService.php  the service of Calling Workers, in namespace App
└── tests/                the test classes below, namespace App\Tests
```

[Windows and Screens](windows.md#assembling-an-application) has `main.php` and the screen,
[Calling Workers](calling-workers.md#making-a-call) has `CountService`, and
[Defining Workers](workers.md#registering-the-worker-in-the-master) shows the worker check and `worker.php`.

Map both namespaces in the repository's `composer.json`, under `autoload-dev` → `psr-4`
([Directory Structure](structure.md#classes-src)), then run `composer dump-autoload`:

```json
"App\\": "apps/counter/src/",
"App\\Tests\\": "apps/counter/tests/"
```

The repository's `phpunit.xml` lists only `php/tests` (its `unit` suite), so a bare `php vendor/bin/phpunit` does not
see your tests. Give PHPUnit the folder instead; it still uses `phpunit.xml` for its settings (strict about
deprecations, notices and warnings, random order):

```sh
php vendor/bin/phpunit apps/counter/tests
php vendor/bin/phpunit apps/counter/tests --exclude-group slow   # leave out tests that start processes
```

Tests that start processes or wait on timers are tagged `#[Group('slow')]`, so the second command gives a quick run
while you work. To run them by name instead, add a suite to `phpunit.xml`, next to `unit`, and use
`--testsuite apps`:

```xml
<testsuite name="apps">
  <directory>apps/counter/tests</directory>
</testsuite>
```

## Testing pure classes

Most of your code is plain PHP: value objects, services, a screen's `build()`. Test it as plain PHP. A screen
needs no shim: make a `ScreenState` yourself, call `build()`, and look at the widgets it returns:

```php
<?php

declare(strict_types=1);

namespace App\Tests;

use App\CounterScreen;
use PHPUnit\Framework\TestCase;
use Raphp\Ui\Screen\ScreenState;
use Raphp\Ui\Widget\Button;
use Raphp\Ui\Widget\Label;
use Raphp\Ui\Widget\Widget;

final class CounterScreenBuildTest extends TestCase
{
    public function testTheButtonAddsOneToTheLabel(): void
    {
        $screen = new CounterScreen();
        $state = new ScreenState($screen->initialState());

        self::assertSame(['Clicked 0 times'], self::labels($screen->build($state)));

        $button = $screen->build($state)->children()[1]; // the Column's second child
        self::assertInstanceOf(Button::class, $button);
        self::assertSame('Add one', $button->label);

        ($button->onClick)(); // what a click runs
        self::assertSame(['Clicked 1 times'], self::labels($screen->build($state)));
    }

    /** @return list<string> every label's text, depth first */
    private static function labels(Widget $widget): array
    {
        $found = $widget instanceof Label ? [$widget->text] : [];
        foreach ($widget->children() as $child) {
            $found = [...$found, ...self::labels($child)];
        }

        return $found;
    }
}
```

Widgets are public readonly objects, so a test can read a button's `label` and call its `onClick` closure, as above.

## Testing async code

A test method can call async code directly. When it waits (`delay()`, a future's `await()`), the
[event loop](event-loop.md) runs until the result is there, then the test goes on. No special base class is
needed:

```php
<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\TestCase;

use function Raphp\Async\async;
use function Raphp\Async\delay;
use function Raphp\Async\await;

final class AsyncTest extends TestCase
{
    public function testTwoWaitsRunAtTheSameTime(): void
    {
        $started = microtime(true);

        $results = await([
            async(static function (): string { delay(0.1); return 'a'; }),
            async(static function (): string { delay(0.1); return 'b'; }),
        ]);

        self::assertSame(['a', 'b'], $results);
        self::assertLessThan(0.18, microtime(true) - $started, 'both waits overlapped');
    }
}
```

Two things to watch:

- An exception thrown in a loop callback (a timer, a fiber nobody awaits) does not fail the test by itself. Collect
  them with `Revolt\EventLoop::setErrorHandler()` in `setUp()` and assert there were none in `tearDown()`.
- A test that waits for something that never happens hangs. Give waits a limit: `new Raphp\Async\TimeoutCancellation(5.0)`.

## Testing a worker

### Its methods directly

A worker's service is a plain class: call its methods. For a method that takes a `ProgressReporter`, pass a small
recorder; for a `Cancellation`, a `DeferredCancellation` you control:

```php
<?php

declare(strict_types=1);

namespace App\Tests;

use Raphp\Async\CancelledException;
use Raphp\Async\DeferredCancellation;
use App\CountService;
use PHPUnit\Framework\TestCase;
use Raphp\Rpc\ProgressReporter;

use function Raphp\Async\async;
use function Raphp\Async\delay;

final class CountServiceTest extends TestCase
{
    public function testItCountsAndReportsEachStep(): void
    {
        $progress = new class implements ProgressReporter {
            /** @var list<array<array-key, mixed>> */
            public array $reports = [];

            public function report(array $params = []): void
            {
                $this->reports[] = $params;
            }
        };

        self::assertSame(3, (new CountService())->to(3, $progress));
        self::assertSame(['done' => 3, 'of' => 3], $progress->reports[2]);
    }

    public function testACancelStopsIt(): void
    {
        $cancel = new DeferredCancellation();
        $count = async(static fn(): int => (new CountService())->to(1000, cancellation: $cancel->getCancellation()));
        delay(0.05);
        $cancel->cancel();

        $this->expectException(CancelledException::class);
        $count->await();
    }
}
```

Called directly, the method throws `Raphp\Async\CancelledException`; through a worker call, the caller gets
`RequestCancelledException` instead ([Calling Workers](calling-workers.md)).

### Through a real supervisor

To test the whole path (the entry script, the method names, parameters crossing the process boundary), start a
real supervisor in the test. Register the application's `main.php`, as the master does: it runs `worker.php` when it
is started as a worker. Always stop the supervisor in `finally`, or the worker outlives the test:

```php
<?php

declare(strict_types=1);

namespace App\Tests;

use Raphp\Async\TimeoutCancellation;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;

#[Group('slow')]
final class CountWorkerTest extends TestCase
{
    public function testTheWorkerAnswersThroughTheSupervisor(): void
    {
        $logger = new NullLogger();
        $supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), $logger), $logger);
        $supervisor->register(new WorkerDefinition('counter', (new SelfCommand())->resolve(__DIR__ . '/../main.php')));
        $supervisor->start();

        try {
            $supervisor->awaitReady('counter', new TimeoutCancellation(10.0));
            $reports = 0;
            $result = $supervisor->call('counter', 'count.to', ['to' => 5], onProgress: static function () use (&$reports): void {
                ++$reports;
            });

            self::assertSame(5, $result);
            self::assertSame(5, $reports);
        } finally {
            $supervisor->stop();
        }
    }
}
```

## Testing an HTTP application

Start the server on `127.0.0.1:0`: the system picks a free port, and `addresses()` says which. Then send real
requests with Raphp's [HTTP client](http-client.md):

```php
<?php

declare(strict_types=1);

namespace App\Tests;

use Raphp\Http\Client\Request as ClientRequest;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Raphp\Http\HttpClient;
use Raphp\Http\HttpServer;

final class HelloRouteTest extends TestCase
{
    public function testTheRouteAnswersOverLoopback(): void
    {
        $server = new HttpServer(new NullLogger());
        $server->route('GET', '/hello', static fn(Request $request): Response => new Response(body: 'hello'));
        $server->expose('127.0.0.1:0'); // port 0: the system picks a free port
        $server->start();

        try {
            $base = 'http://' . $server->addresses()[0];
            $response = (new HttpClient())->request(new ClientRequest("{$base}/hello"));

            self::assertSame(200, $response->getStatus());
            self::assertSame('hello', $response->getBody()->buffer());
            self::assertSame(404, (new HttpClient())->request(new ClientRequest("{$base}/nothing"))->getStatus());
        } finally {
            $server->stop();
        }
    }
}
```

Register your application's real routes and middleware the same way your `main.php` does, ideally through one
function both call ([Routing](routing.md)).

## Testing a screen

`Library::start()` with no settings starts the **headless** shim: the same widgets, layout, input and drawing as a
real window, with no screen. You can run a whole `Application` in a test, click with `input.simulate`, read the
state, and read the picture:

```php
<?php

declare(strict_types=1);

namespace App\Tests;

use App\CounterScreen;
use App\CounterState;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Raphp\Core\Kernel;
use Raphp\Ui\Application;
use Raphp\Ui\Ffi\Loader;
use Raphp\Ui\Ffi\Shim;
use Raphp\Ui\Window;
use Revolt\EventLoop;

use function Raphp\Async\delay;

final class CounterWindowTest extends TestCase
{
    private Shim $shim;

    protected function setUp(): void
    {
        $library = (new Loader(new NullLogger()))->load(
            __DIR__ . '/../../../shim/target/release/libraphp.so',
            __DIR__ . '/../../../shim/include/raphp.h',
        );
        $this->shim = $library->start(); // no backend: headless
    }

    protected function tearDown(): void
    {
        $this->shim->close();
    }

    public function testAClickAddsOneAndTheLoopNeverStalls(): void
    {
        $logger = new NullLogger();
        $app = new Application(new Kernel($logger), $this->shim, $logger);
        $window = $app->open(new CounterScreen(), new Window(width: 320, height: 160));
        $seen = [];

        $exit = $app->run(function (Application $app) use ($window, &$seen): void {
            $longest = 0.0;
            $last = hrtime(true);
            $ticker = EventLoop::repeat(0.01, static function () use (&$last, &$longest): void {
                $now = hrtime(true);
                $longest = max($longest, ($now - $last) / 1e9);
                $last = $now;
            });
            delay(0.05); // the first render reaches the shim

            // A real click, as the user would make it: down and up on the button.
            $at = ['x' => 30, 'y' => 50];
            $this->shim->send([
                ['op' => 'input.simulate', 'window' => $window, 'event' => ['kind' => 'pointer.down', ...$at]],
                ['op' => 'input.simulate', 'window' => $window, 'event' => ['kind' => 'pointer.up', ...$at]],
            ]);
            delay(0.1);

            $state = $app->state($window)?->get();
            $seen['count'] = $state instanceof CounterState ? $state->count : null;

            $this->shim->advance(20); // the headless clock: 20 ms on, and the frames then due are drawn
            $frame = $this->shim->frame($window);
            $seen['size'] = [$frame->width, $frame->height];
            $seen['corner'] = bin2hex(substr($frame->pixels, 0, 4)); // RGBA of the top left pixel

            EventLoop::cancel($ticker);
            $seen['longest'] = $longest;
            $app->quit();
        });

        self::assertSame(0, $exit);
        self::assertSame(1, $seen['count']);
        self::assertSame([320, 160], $seen['size']);
        self::assertSame('ffffffff', $seen['corner'], 'the light theme background');
        self::assertLessThan(0.05, $seen['longest'], 'no turn of the loop took longer than 50 ms');
    }
}
```

What the headless shim gives a test:

- **Input.** `$shim->send([['op' => 'input.simulate', 'window' => $id, 'event' => [...]]])` acts as the user. Events
  are `pointer.down` and `pointer.up` (with `x`, `y`), `pointer.move`, `scroll` (`x`, `y`, `dx`, `dy`), `key.down`
  and `key.up` (`key`, such as `Enter`), and `text` (typed text, into the focused input). Positions are logical
  pixels from the window's top left; the [layout rules](widgets.md#layout) tell you where a widget is.
- **The desktop's dark mode.** `['op' => 'appearance.simulate', 'color_scheme' => 'dark']`.
- **A clock you move.** Headless time passes only when you call `$shim->advance($milliseconds)`. It returns once the
  shim has applied everything sent before and drawn the frames then due; `advance(0)` is just that barrier.
- **The picture.** `$shim->frame($window)` returns a `Frame`: `width`, `height` and `pixels`, RGBA, four bytes a
  pixel, rows from the top. Call `advance()` first. The headless shim always uses its bundled font, so pictures are
  the same on every machine.

> **Warning:** `advance()` blocks the event loop while it waits for the shim. Use it in tests and tools only.

Typed text reaches `onChange` after the application's 0.3 s pause; pass `textDebounce: 0` to the `Application` in
a test to get every change at once ([Text Input](text-input.md)).

The repository's `HelloGuiTest` runs the whole `examples/hello-gui` scenario this way, with its real worker: Scan,
Cancel, crashing the worker, and scanning again. It clicks buttons by handing the application a click event for a
widget id (`$app->onShimEvent(new ShimEvent('click', [...]))`). That method is marked internal; prefer
`input.simulate` in your own tests.

## Checking that the loop never stalls

A frozen window, or a server that stops answering, is a stalled event loop. Measure it: run a 10 ms timer while the
work happens and record the longest gap between two ticks, as the test above does. In the master, anything over
about 50 ms is visible; in `HelloGuiTest` the limit holds while a worker scans 3,000 files. A restart of a worker
spawns a process, which costs the master a short stall (the same test allows 250 ms around a restart).
[Event Loop](event-loop.md) lists the calls that block and what to use instead.

## Helpers that are not part of Raphp

The repository's own tests use helpers in `php/tests/Support`, in the `Raphp\Tests\Support` namespace. They are
**not shipped** with the Raphp package (they are `autoload-dev` only), so do not depend on them; copy what you need.
The useful ones to read:

| Helper | What it does |
|---|---|
| `AsyncTestCase` | collects loop errors, a 30 s watchdog against deadlocks, `eventually()` and `settle()` |
| `ShimFixture` | loads the debug shim built with the test-only commands, or skips the test |
| `ChildProcess` | runs a PHP script as a child, sends it signals, collects its output and exit code |
| `WorkerFixture` | the worker script the process tests start, and facts about a process from `/proc` |
| `FrozenClock` | a PSR-20 clock that always returns the same instant |

Everything used in the samples above (`Application`, `Loader`, `Shim::advance()`, `Shim::frame()`, `Supervisor`,
`HttpServer`, `HttpClient`) is public API.

## The repository's own checks

When you work on Raphp itself, `make` runs the checks (`make help` lists them):

| Target | Runs |
|---|---|
| `make test` | the whole PHPUnit suite (fails on any deprecation, notice or warning) |
| `make test-fast` | PHPUnit without the `slow` group (real processes, timers) |
| `make fast` | formatting check, PHPStan, `test-fast` |
| `make changed` | only the tests and checks for what changed since the last commit |
| `make shim-test` | builds the debug shim with test-only commands, which the PHP shim tests load |
| `make rust` | rustfmt, clippy, the shim's Rust tests, and a check of the C header |
| `make check` | everything: formatting, PHPStan, the API reference check, both shims, PHPUnit, Rust |
| `make window-test` | tests that open real windows on your session; never part of `check` |
| `make bench` | a soak and performance baseline (about 45 s; not part of `check`) |
