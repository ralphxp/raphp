<?php

declare(strict_types=1);

namespace Raphp\Core\App\Internal;

use Raphp\Core\App;

/**
 * `raphp routes`, `raphp config`, `raphp migrate:status` (plan P11.8) and `raphp schedule` (P11.9): the route table,
 * the settings with their secrets masked, the migrations, the scheduled tasks.
 *
 * @internal
 */
final class Inspect
{
    /** What replaces a secret. */
    public const string MASK = '********';

    /** A setting whose name has one of these words is a secret. */
    private const string SECRET_NAME = '/(pass(word|wd)?|secret|token|key|credential|private|salt|auth|dsn|cookie)/i';

    private function __construct() {}

    /**
     * @param list<array{method: string, pattern: string, name: ?string}> $routes
     *
     * @return string the table, or JSON
     */
    public static function routes(array $routes, bool $json): string
    {
        if ($json) {
            return json_encode($routes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
        }
        $rows = [['METHOD', 'PATH', 'NAME'], ...array_map(static fn(array $route): array => [$route['method'], $route['pattern'], $route['name'] ?? ''], $routes)];

        return self::table($rows);
    }

    /**
     * The settings by dotted name, secrets masked.
     *
     * @return array<string, mixed>
     */
    public static function settings(App $app): array
    {
        $flat = [];
        self::flatten($app->settings->all(), '', $flat);
        foreach ($flat as $name => $value) {
            $flat[$name] = self::masked($name, $value);
        }

        return $flat;
    }

    /** @param array<string, mixed> $settings */
    public static function config(array $settings, bool $json): string
    {
        if ($json) {
            return json_encode((object) $settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
        }
        $rows = [];
        foreach ($settings as $name => $value) {
            $rows[] = [$name, json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
        }

        return $rows === [] ? "no settings\n" : self::table($rows);
    }

    /**
     * The table of `raphp schedule`, or JSON.
     *
     * @param list<array{name: string, cron: string, timezone: string, next: string}> $tasks
     */
    public static function schedule(array $tasks, bool $json): string
    {
        if ($json) {
            return json_encode($tasks, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
        }
        if ($tasks === []) {
            return "no scheduled tasks\n";
        }
        $rows = [['TASK', 'WHEN', 'TIME ZONE', 'NEXT']];
        foreach ($tasks as $task) {
            $rows[] = [$task['name'], $task['cron'], $task['timezone'], $task['next']];
        }

        return self::table($rows);
    }

    /**
     * The table of `raphp migrate:status`, or JSON.
     *
     * @param list<array{name: string, batch: ?int, appliedAt: ?string, file: bool}> $migrations
     */
    public static function migrations(array $migrations, bool $json): string
    {
        if ($json) {
            return json_encode($migrations, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
        }
        if ($migrations === []) {
            return "no migrations\n";
        }
        $rows = [['MIGRATION', 'BATCH', 'APPLIED (UTC)']];
        foreach ($migrations as $migration) {
            $applied = $migration['appliedAt'] ?? 'pending';
            $rows[] = [$migration['name'], (string) $migration['batch'], $migration['file'] ? $applied : "{$applied}, its file is gone"];
        }

        return self::table($rows);
    }

    /**
     * A secret's value as `********` (empty and null ones as they are: it shows the secret is not set). In any other
     * string, the passwords in URLs (`postgresql://app:********@host/db`) and DSNs (`password=********`, `pwd=`).
     */
    public static function masked(string $name, mixed $value): mixed
    {
        if ($value === null || $value === '' || \is_bool($value)) {
            return $value;
        }
        $dot = strrpos($name, '.');
        $last = $dot === false ? $name : substr($name, $dot + 1);
        if (preg_match(self::SECRET_NAME, $last) === 1) {
            return self::MASK;
        }
        if (!\is_string($value)) {
            return $value;
        }
        $value = (string) preg_replace('#\b([a-z][a-z0-9+.\-]*://[^:/?\#@\s]*):[^@/?\#\s]*@#i', '$1:' . self::MASK . '@', $value);

        return (string) preg_replace('/(\b(pass(word|wd)?|pwd)\s*=\s*)[^;&\s]*/i', '${1}' . self::MASK, $value);
    }

    /**
     * @param array<array-key, mixed> $values
     * @param array<string, mixed> $flat
     */
    private static function flatten(array $values, string $prefix, array &$flat): void
    {
        foreach ($values as $key => $value) {
            $name = $prefix . $key;
            if (\is_array($value) && !array_is_list($value)) {
                self::flatten($value, "{$name}.", $flat);

                continue;
            }
            $flat[$name] = $value;
        }
    }

    /** @param list<list<string>> $rows */
    private static function table(array $rows): string
    {
        $widths = [];
        foreach ($rows as $row) {
            foreach ($row as $i => $cell) {
                $widths[$i] = max($widths[$i] ?? 0, mb_strlen($cell));
            }
        }
        $out = '';
        foreach ($rows as $row) {
            $cells = [];
            foreach ($row as $i => $cell) {
                $cells[] = $cell . str_repeat(' ', $widths[$i] - mb_strlen($cell));
            }
            $out .= rtrim(implode('  ', $cells)) . "\n";
        }

        return $out;
    }
}
