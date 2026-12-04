<?php

declare(strict_types=1);

namespace Raphp\Network;

use function Amp\Dns\dnsResolver;

use Raphp\Dns\Internal\AmpResolver;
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
 * {@see self::resolver()} is the one resolver of the current event loop, shared so its cache is. {@see self::install()}
 * also makes it the one Amp's connections use (`Amp\Dns\dnsResolver()`): the HTTP client and the WebSocket connector,
 * until they are replaced (P10.7, P10.9). Each of those installs it when it is made, so an Amp resolver of your own
 * goes in after them, and stays.
 */
final class Dns
{
    /** @var ?WeakMap<Driver, Resolver> the resolver of each loop */
    private static ?WeakMap $resolvers = null;

    /** @var ?WeakMap<Driver, true> the loops whose Amp resolver it has been made */
    private static ?WeakMap $installed = null;

    private function __construct() {}

    /** Makes Raphp's resolver Amp's too, once per event loop. */
    public static function install(): void
    {
        $driver = EventLoop::getDriver();
        self::$installed ??= new WeakMap();
        if (isset(self::$installed[$driver])) {
            return;
        }
        self::$installed[$driver] = true;
        dnsResolver(new AmpResolver(self::resolver()));
    }

    /** The resolver of the current event loop, with the system's configuration. */
    public static function resolver(): Resolver
    {
        $driver = EventLoop::getDriver();
        self::$resolvers ??= new WeakMap();

        return self::$resolvers[$driver] ??= new Resolver();
    }
}
