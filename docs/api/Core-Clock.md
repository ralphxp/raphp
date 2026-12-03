# `Raphp\Core\Clock`

Generated from the code; do not edit by hand ([index](README.md)).

## SystemClock

`final class Raphp\Core\Clock\SystemClock` implements `Psr\Clock\ClockInterface`

The PSR-20 clock: wall-clock time in UTC.

Use it for timestamps and for logic that tests need to control. Never use it to measure
elapsed time, because wall-clock time can step: use `hrtime(true)` or `Amp\now()` for that
(FRAMEWORK 4.9).

### SystemClock::now()

```php
public function now(): DateTimeImmutable
```
