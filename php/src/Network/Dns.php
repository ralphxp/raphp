<?php

declare(strict_types=1);

namespace Raphp\Network;

use Raphp\Dns\Resolver;
use Revolt\EventLoop;
use Revolt\EventLoop\Driver;
use WeakMap;

/**
 * Name resolution that never blocks the loop (plan P8.1; Raphp's own resolver since P10.3c, {@see Resolver}): the hosts
 * file first, then the nameservers of the system (`resolv.conf`, or Windows' adapters) over UDP and TCP, answers
 * cached by their TTL. With no usable configuration it asks 127.0.0.1:53, as the C library does, never a blocking
 * lookup (F87).
 *
 * {@see self::resolver()} is the one resolver of the current event loop, shared so its cache is.
 */
final class Dns
{
    /** @var ?WeakMap<Driver, Resolver> the resolver of each loop */
    private static ?WeakMap $resolvers = null;

    private function __construct() {}

    /** The resolver of the current event loop, with the system's configuration. */
    public static function resolver(): Resolver
    {
        $driver = EventLoop::getDriver();
        self::$resolvers ??= new WeakMap();

        return self::$resolvers[$driver] ??= new Resolver();
    }
}
