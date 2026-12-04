<?php

declare(strict_types=1);

namespace Raphp\Dns;

/** The hosts file: `/etc/hosts`, or `%SystemRoot%\System32\drivers\etc\hosts` on Windows. */
final class HostsFile
{
    private function __construct() {}

    public static function path(): string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $root = getenv('SystemRoot');

            return (is_string($root) && $root !== '' ? $root : 'C:\Windows') . '\System32\drivers\etc\hosts';
        }

        return '/etc/hosts';
    }

    /**
     * Reads a hosts file; a missing or unreadable one has no names.
     *
     * @return array<string, list<string>> lowercase name => its addresses, in the file's order
     */
    public static function load(?string $path = null): array
    {
        $path ??= self::path();
        $content = is_file($path) && is_readable($path) ? @file_get_contents($path) : false;

        return $content === false ? [] : self::parse($content);
    }

    /** @return array<string, list<string>> */
    public static function parse(string $content): array
    {
        $hosts = [];
        $lines = preg_split('/\R/', $content);
        foreach ($lines === false ? [] : $lines as $line) {
            $line = trim(explode('#', $line, 2)[0]);
            $fields = preg_split('/\s+/', $line);
            $fields = $fields === false ? [] : $fields;
            if (count($fields) < 2 || filter_var($fields[0], FILTER_VALIDATE_IP) === false) {
                continue;
            }
            $ip = $fields[0];
            foreach (array_slice($fields, 1) as $name) {
                $name = strtolower(rtrim($name, '.'));
                if ($name !== '' && !in_array($ip, $hosts[$name] ?? [], true)) {
                    $hosts[$name][] = $ip;
                }
            }
        }

        return $hosts;
    }
}
