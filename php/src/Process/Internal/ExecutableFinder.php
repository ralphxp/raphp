<?php

declare(strict_types=1);

namespace Raphp\Process\Internal;

/**
 * Finds a program the way a shell would, so a missing one is reported by name before anything starts. On Windows
 * (plan P10.13) `PATH` is split at `;`, a name without an extension is tried with each of `PATHEXT` (`.COM`, `.EXE`,
 * `.BAT`, `.CMD` by default), and either slash makes it a path.
 *
 * @internal
 */
final class ExecutableFinder
{
    /**
     * @param array<string, string> $environment its PATH is searched
     *
     * @return string|null the full path, or null when there is no such executable file
     */
    public static function find(string $name, array $environment, ?string $workingDirectory = null, string $system = PHP_OS_FAMILY): ?string
    {
        $windows = $system === 'Windows';
        $candidates = $windows ? self::withExtensions($name, $environment) : [$name];

        if (str_contains($name, '/') || ($windows && str_contains($name, '\\'))) {
            foreach ($candidates as $candidate) {
                $path = self::absolute($candidate, $windows) || $workingDirectory === null ? $candidate : rtrim($workingDirectory, '/\\') . '/' . $candidate;
                if (self::runnable($path, $windows)) {
                    return $path;
                }
            }

            return null;
        }

        foreach (explode($windows ? ';' : ':', self::variable($environment, 'PATH', $windows) ?? '') as $directory) {
            foreach ($candidates as $candidate) {
                $path = ($directory === '' ? '.' : rtrim($directory, $windows ? '/\\' : '/')) . '/' . $candidate; // Windows takes / too
                if (self::runnable($path, $windows)) {
                    return $path;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $environment
     *
     * @return list<string>
     */
    private static function withExtensions(string $name, array $environment): array
    {
        if (pathinfo($name, PATHINFO_EXTENSION) !== '') {
            return [$name];
        }
        $extensions = array_filter(explode(';', self::variable($environment, 'PATHEXT', true) ?? '.COM;.EXE;.BAT;.CMD'), static fn(string $extension): bool => $extension !== '');

        return array_values(array_map(static fn(string $extension): string => $name . strtolower($extension), $extensions));
    }

    /** @param array<string, string> $environment */
    private static function variable(array $environment, string $name, bool $anyCase): ?string
    {
        if (!$anyCase) {
            return $environment[$name] ?? null;
        }
        foreach ($environment as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    private static function absolute(string $path, bool $windows): bool
    {
        return $path[0] === '/' || ($windows && ($path[0] === '\\' || preg_match('/\A[A-Za-z]:[\\\\\/]/', $path) === 1));
    }

    private static function runnable(string $path, bool $windows): bool
    {
        return is_file($path) && ($windows || is_executable($path));
    }
}
