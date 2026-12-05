<?php

declare(strict_types=1);

namespace Raphp\Dns;

use Closure;
use Raphp\Process\Internal\CommandProcess;

/**
 * The system configuration on Windows: the nameservers of the network adapters, as PowerShell reports them, and the
 * hosts file. The query runs once, the first time a name is resolved (see {@see self::powershell()} on blocking).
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

    /**
     * Asks PowerShell, on Raphp's own process code (P10.10). Windows pipes cannot be read without blocking in PHP, so
     * this read may hold the loop while PowerShell answers, once per resolver; P10.13 makes it wait without blocking.
     */
    private static function powershell(): string
    {
        $process = CommandProcess::start([
            'powershell',
            '-NoProfile',
            '-Command',
            'Get-CimInstance Win32_NetworkAdapterConfiguration | Where-Object { $_.DNSServerSearchOrder } | ForEach-Object { $_.DNSServerSearchOrder }',
        ], null, getenv(), inputFile: ''); // no input: NUL, not a pipe
        try {
            $output = \Raphp\Stream\buffer($process->stdout);
            if ($process->join() !== 0) {
                throw new DnsException('cannot read the nameservers from Windows: PowerShell failed');
            }
        } finally {
            $process->close();
        }

        return $output;
    }
}
