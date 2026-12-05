<?php

declare(strict_types=1);

namespace Raphp\Database;

use Raphp\Core\App\Settings;
use Raphp\Core\Config\InvalidConfigException;

/**
 * How an application reaches its database (plan P11.2c): read from `config/database.php` by
 * {@see \Raphp\Core\App\AppBuilder::withDatabase()}.
 *
 * ```php
 * return [
 *     'url' => $env('DATABASE_URL'),        // postgresql://user:password@host:5432/name, or a PDO DSN (pgsql:...)
 *     'workers' => $env('DB_WORKERS', 2),   // database workers: queries that can run at once
 *     'timeout' => $env('DB_TIMEOUT', 30),  // seconds a query may take
 * ];
 * ```
 *
 * In a URL, the user name and the password are percent-encoded; `?host=/run/postgresql` names a socket folder, and
 * `sslmode`, `connect_timeout` and `application_name` are passed on. A PDO DSN is taken as it is, with `username` and
 * `password` beside it if it holds none. Nothing of the URL is ever put into an error message: it may hold a password.
 */
final readonly class DatabaseConfig
{
    /** The query parameters of a URL passed on to the DSN. */
    private const array PASSED_ON = ['host', 'sslmode', 'connect_timeout', 'application_name'];

    /**
     * @param int $workers how many database workers, so how many queries can run at once
     * @param float|null $timeout seconds a query may take; null: no limit
     */
    public function __construct(
        public string $dsn,
        #[\SensitiveParameter]
        public ?string $user = null,
        #[\SensitiveParameter]
        public ?string $password = null,
        public int $workers = 2,
        public ?float $timeout = 30.0,
    ) {}

    /**
     * Reads `{$key}.url` (with `.username` and `.password` for a DSN), `{$key}.workers` and `{$key}.timeout`.
     *
     * @throws InvalidConfigException when a value is missing or not valid; the message never holds the URL
     */
    public static function fromSettings(Settings $settings, string $key = 'database'): self
    {
        $url = $settings->get("{$key}.url");
        if (!\is_string($url) || trim($url) === '') {
            throw InvalidConfigException::because("{$key}.url", ['no database is given: set DATABASE_URL (postgresql://user:password@host:5432/name)']);
        }
        $workers = self::number($settings->get("{$key}.workers", 2));
        if ($workers === null || $workers < 1 || $workers > 64 || floor($workers) !== $workers) {
            throw InvalidConfigException::because("{$key}.workers", ['the number of database workers is a whole number from 1 to 64']);
        }
        $timeout = $settings->get("{$key}.timeout", 30);
        $seconds = $timeout === null ? null : self::number($timeout);
        if ($timeout !== null && !($seconds > 0)) { // (null is not above 0)
            throw InvalidConfigException::because("{$key}.timeout", ['the query timeout is a number of seconds above 0, or null for none']);
        }
        $url = trim($url);
        if (preg_match('/\A[a-z]+:(?!\/\/)/', $url) === 1) {
            $user = $settings->get("{$key}.username");
            $password = $settings->get("{$key}.password");

            return new self($url, \is_string($user) ? $user : null, \is_string($password) ? $password : null, (int) $workers, $seconds);
        }
        [$dsn, $user, $password] = self::parseUrl($url, $key);

        return new self($dsn, $user, $password, (int) $workers, $seconds);
    }

    /**
     * @return array{string, ?string, ?string} the DSN, the user, the password
     *
     * @throws InvalidConfigException
     */
    private static function parseUrl(#[\SensitiveParameter] string $url, string $key): array
    {
        $parts = preg_match('~\Apostgres(?:ql)?://(?:(?<user>[^:@/]*)(?::(?<password>[^@/]*))?@)?(?<host>\[[0-9a-fA-F:.]+\]|[^:/?\[\]]*)(?::(?<port>\d{1,5}))?(?:/(?<name>[^?]*))?(?:\?(?<query>.*))?\z~', $url, $match) === 1;
        if (!$parts) {
            throw InvalidConfigException::because("{$key}.url", ['not a database URL: postgresql://user:password@host:5432/name, or a PDO DSN such as pgsql:host=...;dbname=...']);
        }
        $values = ['host' => trim($match['host'], '[]'), 'port' => $match['port'] ?? '', 'dbname' => rawurldecode($match['name'] ?? '')];
        parse_str($match['query'] ?? '', $query);
        foreach ($query as $name => $value) {
            if (!\in_array($name, self::PASSED_ON, true) || !\is_string($value)) {
                throw InvalidConfigException::because("{$key}.url", ["the URL parameter \"{$name}\" is not one Raphp passes on (" . implode(', ', self::PASSED_ON) . ')']);
            }
            $values[$name] = $value;
        }
        $pairs = [];
        foreach ($values as $name => $value) {
            if ($value === '') {
                continue;
            }
            if (str_contains($value, ';')) {
                throw InvalidConfigException::because("{$key}.url", ["the {$name} of the URL holds a \";\""]);
            }
            $pairs[] = "{$name}={$value}";
        }
        $user = $match['user'] === '' ? null : rawurldecode($match['user']);
        $password = $match['password'] === '' ? null : rawurldecode($match['password']);

        return ['pgsql:' . implode(';', $pairs), $user, $password];
    }

    private static function number(mixed $value): ?float
    {
        if (\is_int($value) || \is_float($value)) {
            return (float) $value;
        }

        return \is_string($value) && is_numeric($value) ? (float) $value : null; // (spaces around a number are allowed)
    }
}
