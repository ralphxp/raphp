<?php

declare(strict_types=1);

namespace Raphp\Dns;

/**
 * Where and how to resolve: the nameservers (`ip:port`, `[ipv6]:port`), the hosts file's names, the search domains
 * for short names, and the time and attempts allowed per nameserver (as `resolv.conf` has them).
 */
final readonly class DnsConfig
{
    /**
     * @param list<string> $nameservers
     * @param array<string, list<string>> $hosts lowercase name => its addresses, in the file's order
     * @param list<string> $search
     * @param float $timeout seconds to wait for one nameserver's answer
     * @param int $attempts rounds over all the nameservers
     * @param int $ndots a name with fewer dots tries the search domains first
     */
    public function __construct(
        public array $nameservers,
        public array $hosts = [],
        public array $search = [],
        public float $timeout = 3.0,
        public int $attempts = 2,
        public int $ndots = 1,
    ) {
        if ($nameservers === []) {
            throw new \InvalidArgumentException('a DNS configuration needs at least one nameserver');
        }
        foreach ($nameservers as $nameserver) {
            if (preg_match('/\A(\d{1,3}(\.\d{1,3}){3}|\[[0-9a-fA-F:.]+\]):\d{1,5}\z/', $nameserver) !== 1) {
                throw new \InvalidArgumentException("a nameserver is ip:port or [ipv6]:port, not {$nameserver}");
            }
        }
        if (!($timeout > 0) || $attempts < 1 || $ndots < 0) {
            throw new \InvalidArgumentException('the timeout must be positive, the attempts at least 1, ndots not negative');
        }
    }
}
