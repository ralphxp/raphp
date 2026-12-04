<?php

declare(strict_types=1);

namespace Raphp\Core\Container;

use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Raphp\Core\Clock\SystemClock;
use Raphp\Core\Config\Config;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Filesystem\CooperativeFilesystem;
use Raphp\Filesystem\Filesystem;

/**
 * The composition root: builds the PSR-11 container (Raphp's own {@see Container} since P10.8; PHP-DI before, D24).
 *
 * It is the only place that wires services. Everything else receives its dependencies
 * through its constructor (O9). There are no helpers and no static access to the container.
 *
 * A constructor or factory may wait: another fiber asking for the same service meanwhile waits
 * for it and gets the same one (risk R24, closed in P10.8).
 */
final class ContainerFactory
{
    /**
     * @param array<string, mixed> $overrides service definitions keyed by service id ({@see autowire()},
     *                                        {@see factory()}, {@see get()}, a closure or a value), that
     *                                        replace the defaults (used by tests and to swap an implementation)
     */
    public function create(Config $config, array $overrides = []): ContainerInterface
    {
        return new Container(array_replace([
            Config::class => $config,
            ClockInterface::class => autowire(SystemClock::class),
            Filesystem::class => autowire(CooperativeFilesystem::class),
            LoggerInterface::class => factory(
                static fn(Config $config, ClockInterface $clock): LoggerInterface => (new LoggerFactory())->create(
                    $config->logLevel,
                    clock: $clock,
                ),
            ),
        ], $overrides));
    }
}
