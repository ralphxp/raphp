<?php

declare(strict_types=1);

namespace Raphp\Dns;

/** The configuration of the system PHP runs on: {@see WindowsConfigLoader} on Windows, {@see ResolvConfLoader} elsewhere. */
final readonly class SystemConfigLoader implements ConfigLoader
{
    public function load(): DnsConfig
    {
        return PHP_OS_FAMILY === 'Windows' ? (new WindowsConfigLoader())->load() : (new ResolvConfLoader())->load();
    }
}
