<?php

declare(strict_types=1);

namespace App;

use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;

use function Raphp\Async\delay;

use Raphp\Core\App;
use Raphp\Core\Kernel;

/**
 * `raphp schedule-check` of the scheduler test (P11.9): serves, waits for the minute boundary the clock puts 1.5 s
 * ahead, prints when the scheduled task ran, by that clock.
 */
final class ScheduleCheck
{
    /** @var list<float> */
    public static array $ran = [];

    public static function stamp(ClockInterface $clock): void
    {
        self::$ran[] = (float) $clock->now()->format('U.u');
    }

    /** @param list<string> $arguments */
    public static function run(App $app, array $arguments): int
    {
        return $app->serve('127.0.0.1:0', static function (string $address, Kernel $kernel, ContainerInterface $container): void {
            $clock = $container->get(ClockInterface::class);
            if (!$clock instanceof NearMinuteClock) {
                throw new \LogicException('the container has not the fixture\'s clock');
            }
            for ($i = 0; $i < 500 && self::$ran === []; $i++) {
                delay(0.01);
            }
            delay(0.2); // the failing task runs at the same time; its log line is written
            fwrite(STDOUT, json_encode(['boundary' => $clock->boundary, 'ran' => self::$ran], JSON_THROW_ON_ERROR) . "\n");
            $kernel->stop(0);
        });
    }
}
