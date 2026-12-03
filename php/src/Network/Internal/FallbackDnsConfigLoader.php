<?php

declare(strict_types=1);

namespace Raphp\Network\Internal;

use Amp\Dns\DnsConfig;
use Amp\Dns\DnsConfigException;
use Amp\Dns\DnsConfigLoader;
use Amp\Dns\HostLoader;
use Amp\Dns\UnixDnsConfigLoader;

/**
 * The system's DNS configuration (`/etc/resolv.conf`, `/etc/hosts`) as Amp reads it, with glibc's answer when there is
 * none: a missing `resolv.conf`, or one that names no nameserver, means `127.0.0.1:53`, and the hosts file still
 * applies (F87). Amp would instead mark its configuration as failed and resolve every name after that through the
 * blocking `gethostbynamel()`, stalling the loop for as long as each lookup takes, for the life of the process.
 *
 * @internal
 */
final readonly class FallbackDnsConfigLoader implements DnsConfigLoader
{
    public function __construct(
        private DnsConfigLoader $system = new UnixDnsConfigLoader(),
        private HostLoader $hosts = new HostLoader(),
        private string $nameserver = '127.0.0.1:53',
    ) {}

    #[\Override]
    public function loadConfig(): DnsConfig
    {
        try {
            return $this->system->loadConfig();
        } catch (DnsConfigException) {
            return new DnsConfig([$this->nameserver], $this->hosts->loadHosts());
        }
    }
}
