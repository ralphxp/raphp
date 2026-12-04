<?php

declare(strict_types=1);

namespace Raphp\Core\Logging;

/**
 * The eight PSR-3 severity levels, most severe first.
 *
 * Config holds one of these instead of a string, so an invalid level cannot exist once a
 * Config has been built. The backing values are the PSR-3 level names.
 */
enum LogLevel: string
{
    case Emergency = 'emergency';
    case Alert = 'alert';
    case Critical = 'critical';
    case Error = 'error';
    case Warning = 'warning';
    case Notice = 'notice';
    case Info = 'info';
    case Debug = 'debug';

    /** How severe: debug is 100, emergency 600 (RFC 5424's order, the numbers Monolog used). */
    public function severity(): int
    {
        return match ($this) {
            self::Debug => 100,
            self::Info => 200,
            self::Notice => 250,
            self::Warning => 300,
            self::Error => 400,
            self::Critical => 500,
            self::Alert => 550,
            self::Emergency => 600,
        };
    }

    /** The name in log lines: `ERROR`, `INFO`. */
    public function name(): string
    {
        return strtoupper($this->value);
    }

    public function isAtLeast(self $level): bool
    {
        return $this->severity() >= $level->severity();
    }

    /**
     * Looks a level up by name, ignoring case. Returns null for anything that is not a level.
     */
    public static function fromName(string $name): ?self
    {
        return self::tryFrom(strtolower($name));
    }
}
