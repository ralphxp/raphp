# Dates and Time

Raphp reads the current time through a PSR-20 clock, so your code can be tested at any date. Waiting and repeating
work are done with Amp and Revolt timers, which never block the event loop.

## Reading the current time

[`SystemClock`](../api/Core-Clock.md#systemclock) is the PSR-20 clock. It gives wall-clock time in UTC:

```php
<?php

declare(strict_types=1);

use Raphp\Core\Clock\SystemClock;

require __DIR__ . '/../../vendor/autoload.php';

$now = (new SystemClock())->now();                               // a DateTimeImmutable
echo $now->getTimezone()->getName(), ' ', $now->format(DATE_ATOM), "\n";   // UTC 2026-12-02T17:45:48+00:00
```

Convert to the user's time zone only when you display a date: `$now->setTimezone(new DateTimeZone('Europe/Paris'))`.

> **Warning:** do not use the clock to measure how long something took. Wall-clock time can jump (NTP, a manual
> change). Use `Amp\now()` or `hrtime(true)`, which only go forward:
>
> ```php
> use function Raphp\Async\delay;
> use function Amp\now;
>
> $started = now();
> delay(0.25);
> printf("waited %.2f s\n", now() - $started);   // waited 0.26 s
> ```

## Depending on the clock

Ask for `Psr\Clock\ClockInterface` instead of calling `new DateTimeImmutable()` or `time()`:

```php
use Psr\Clock\ClockInterface;

final readonly class Greeter
{
    public function __construct(private ClockInterface $clock) {}

    public function greeting(): string
    {
        return (int) $this->clock->now()->format('H') < 12 ? 'Good morning' : 'Good afternoon';
    }
}
```

The [container](container.md) gives `SystemClock` for `ClockInterface`, and the logger it builds takes its times from
the same clock.

## Replacing the clock in tests

Any class with a `now()` method that returns a `DateTimeImmutable` will do. Raphp does not ship one, so write a small
one for your tests:

```php
final class FixedClock implements ClockInterface
{
    public function __construct(private DateTimeImmutable $now) {}

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(string $interval): void
    {
        $this->now = $this->now->modify($interval);
    }
}

$clock = new FixedClock(new DateTimeImmutable('2026-01-01 09:30:00', new DateTimeZone('UTC')));
$greeter = new Greeter($clock);
echo $greeter->greeting(), "\n";   // Good morning
$clock->advance('+4 hours');
echo $greeter->greeting(), "\n";   // Good afternoon
```

Pass it to the container as an override, or to `LoggerFactory::create()` as its fourth argument to get log lines at
fixed times. See [testing](testing.md).

## Waiting

`Raphp\Async\delay($seconds)` suspends the current fiber; everything else keeps running. Never use `sleep()` or `usleep()`,
which stop the whole process.

```php
use function Raphp\Async\delay;

delay(0.5);                              // half a second
delay(5.0, true, $cancellation);         // ends early with CancelledException when $cancellation is triggered
```

## Timers

`Revolt\EventLoop` runs a callback later, or again and again. Each call returns an id; `EventLoop::cancel($id)` stops
it:

```php
use Revolt\EventLoop;

$ticks = 0;
EventLoop::repeat(0.1, static function (string $id) use (&$ticks): void {
    $ticks++;
    echo "tick {$ticks}\n";
    if ($ticks === 3) {
        EventLoop::cancel($id);            // a repeating timer can stop itself
    }
});

$once = EventLoop::delay(0.05, static function (): void { echo "once\n"; });
$never = EventLoop::delay(0.2, static function (): void { echo "never\n"; });
EventLoop::cancel($never);

delay(0.5);   // prints once, tick 1, tick 2, tick 3
```

- The callback gets the timer's id as its argument.
- A timer callback must return nothing. A callback that returns a value, such as `fn() => print('x')`, is an error
  that ends the program. Use a `function (): void { ... }` body.
- An exception thrown in a timer callback also ends the program, through the [kernel](lifecycle.md). Catch errors
  inside the callback, or start the work as a [background task](background-tasks.md).
- Cancel your timers in a shutdown hook. A repeating timer keeps the loop alive.

More on fibers and the loop: [the event loop](event-loop.md).
