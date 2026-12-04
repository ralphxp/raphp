<?php

declare(strict_types=1);

namespace Raphp\Dns;

/** A configuration given, not read from the system: for tests, or a server that names its own nameservers. */
final readonly class StaticConfigLoader implements ConfigLoader
{
    public function __construct(private DnsConfig $config) {}

    public function load(): DnsConfig
    {
        return $this->config;
    }
}
