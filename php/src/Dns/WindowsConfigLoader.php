<?php

declare(strict_types=1);

namespace Raphp\Dns;

use Closure;

/**
 * The system configuration on Windows: the nameservers of the network adapters, as PowerShell reports them, and the
 * hosts file. The query runs once, the first time a name is resolved, without blocking the event loop.
 */
final readonly class WindowsConfigLoader implements ConfigLoader
{
    /** @var Closure(): string */
    private Closure $query;

    /** @param ?Closure(): string $query gives the nameservers, one address per line (the default asks PowerShell) */
    public function __construct(?Closure $query = null, private ?string $hostsPath = null)
    {
        $this->query = $query ?? self::powershell(...);
    }

    public function load(): DnsConfig
    {
        return self::parse(($this->query)(), HostsFile::load($this->hostsPath));
    }

    /** @param array<string, list<string>> $hosts */
    public static function parse(string $output, array $hosts = []): DnsConfig
    {
        $nameservers = [];
        $lines = preg_split('/\R/', $output);
        foreach ($lines === false ? [] : $lines as $line) {
            $ip = trim($line);
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            $nameserver = str_contains($ip, ':') ? "[{$ip}]:53" : "{$ip}:53";
            if (!in_array($nameserver, $nameservers, true)) {
                $nameservers[] = $nameserver;
            }
        }

        return new DnsConfig($nameservers === [] ? [ResolvConfLoader::FALLBACK] : $nameservers, $hosts);
    }

    /** Asks PowerShell through amphp/process (non-blocking), until Raphp's own processes run on Windows (P10.10, P10.13). */
    private static function powershell(): string
    {
        $process = \Amp\Process\Process::start([
            'powershell',
            '-NoProfile',
            '-Command',
            'Get-CimInstance Win32_NetworkAdapterConfiguration | Where-Object { $_.DNSServerSearchOrder } | ForEach-Object { $_.DNSServerSearchOrder }',
        ]);
        $output = \Raphp\Stream\buffer($process->getStdout());
        if ($process->join() !== 0) {
            throw new DnsException('cannot read the nameservers from Windows: PowerShell failed');
        }

        return $output;
    }
}
