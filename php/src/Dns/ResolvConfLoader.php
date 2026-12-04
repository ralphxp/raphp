<?php

declare(strict_types=1);

namespace Raphp\Dns;

/**
 * The system configuration on Linux, macOS and the BSDs: `resolv.conf` (`nameserver`, `search` or `domain`, and the
 * `timeout:`, `attempts:` and `ndots:` options) and the hosts file. With no usable `resolv.conf` it asks 127.0.0.1:53,
 * as the C library does, and never falls back to a blocking lookup (F87).
 */
final readonly class ResolvConfLoader implements ConfigLoader
{
    public const string FALLBACK = '127.0.0.1:53';

    public function __construct(private string $path = '/etc/resolv.conf', private ?string $hostsPath = null) {}

    public function load(): DnsConfig
    {
        $content = is_file($this->path) && is_readable($this->path) ? @file_get_contents($this->path) : false;

        return self::parse($content === false ? '' : $content, HostsFile::load($this->hostsPath));
    }

    /** @param array<string, list<string>> $hosts */
    public static function parse(string $content, array $hosts = []): DnsConfig
    {
        $nameservers = [];
        $search = [];
        $timeout = 3.0;
        $attempts = 2;
        $ndots = 1;
        $lines = preg_split('/\R/', $content);
        foreach ($lines === false ? [] : $lines as $line) {
            $fields = preg_split('/\s+/', trim(preg_replace('/[#;].*/', '', $line) ?? ''));
            $fields = $fields === false ? [] : $fields;
            switch ($fields[0] ?? '') {
                case 'nameserver':
                    $ip = $fields[1] ?? '';
                    $ip = explode('%', $ip)[0]; // an IPv6 zone (fe80::1%eth0) cannot be used in an address here
                    if (filter_var($ip, FILTER_VALIDATE_IP) !== false && count($nameservers) < 3) {
                        $nameservers[] = str_contains($ip, ':') ? "[{$ip}]:53" : "{$ip}:53";
                    }
                    break;
                case 'search':
                case 'domain':
                    $search = array_values(array_filter(array_map(static fn(string $domain): string => strtolower(rtrim($domain, '.')), array_slice($fields, 1)), static fn(string $domain): bool => $domain !== ''));
                    break;
                case 'options':
                    foreach (array_slice($fields, 1) as $option) {
                        [$key, $value] = explode(':', $option, 2) + [1 => ''];
                        if ($key === 'timeout' && ctype_digit($value) && (int) $value > 0) {
                            $timeout = (float) min(30, (int) $value);
                        } elseif ($key === 'attempts' && ctype_digit($value) && (int) $value > 0) {
                            $attempts = min(5, (int) $value);
                        } elseif ($key === 'ndots' && ctype_digit($value)) {
                            $ndots = min(15, (int) $value);
                        }
                    }
                    break;
            }
        }

        return new DnsConfig($nameservers === [] ? [self::FALLBACK] : $nameservers, $hosts, $search, $timeout, $attempts, $ndots);
    }
}
