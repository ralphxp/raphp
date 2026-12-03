<?php

declare(strict_types=1);

namespace Raphp\Network;

use Amp\Dns\DnsResolver;

use function Amp\Dns\dnsResolver;

use Amp\Dns\Rfc1035StubDnsResolver;
use Raphp\Network\Internal\FallbackDnsConfigLoader;
use Revolt\EventLoop;
use Revolt\EventLoop\Driver;
use WeakMap;

/**
 * Name resolution that never blocks the loop (plan P8.1), through amphp/dns: queries over UDP (TCP for long answers)
 * to the nameservers of `/etc/resolv.conf`, the hosts file first, answers cached by their TTL.
 *
 * Amp's resolver already does this, except on a system with no usable `resolv.conf` (a container without a network,
 * a minimal image): there it falls back, silently and for good, to PHP's blocking `gethostbynamel()` (F87). The
 * resolver of {@see self::resolver()} does what glibc does instead: it asks `127.0.0.1:53` and still reads the hosts
 * file. {@see self::install()} makes it the one every Amp connection uses (`Amp\Dns\dnsResolver()`): the HTTP
 * client, the WebSocket connector, {@see Network::connect()}; each of those installs it when it is made, so a
 * resolver of your own goes in after them (`Amp\Dns\dnsResolver($yours)`), and stays.
 */
final class Dns
{
    /** @var ?WeakMap<Driver, true> the loops it has been installed on */
    private static ?WeakMap $installed = null;

    private function __construct() {}

    /**
     * Makes {@see self::resolver()} Amp's resolver for the current event loop, once: a resolver set afterwards with
     * `Amp\Dns\dnsResolver($yours)` stays.
     */
    public static function install(): void
    {
        $driver = EventLoop::getDriver();
        self::$installed ??= new WeakMap();
        if (isset(self::$installed[$driver])) {
            return;
        }
        self::$installed[$driver] = true;
        dnsResolver(self::resolver());
    }

    /** A new resolver over the system's configuration, never falling back to a blocking lookup. */
    public static function resolver(): DnsResolver
    {
        return new Rfc1035StubDnsResolver(null, new FallbackDnsConfigLoader());
    }
}
