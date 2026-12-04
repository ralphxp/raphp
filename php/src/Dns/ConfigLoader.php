<?php

declare(strict_types=1);

namespace Raphp\Dns;

/** Finds the DNS configuration: the system's, or one given. */
interface ConfigLoader
{
    public function load(): DnsConfig;
}
