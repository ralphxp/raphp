<?php

declare(strict_types=1);

namespace Raphp\Filesystem;

use InvalidArgumentException;
use Raphp\Error\Text;

/**
 * POSIX path helpers (plan P8.1): pure string work, nothing is looked up on disk, so `..` is resolved by the text and
 * a symbolic link is not followed. For a path from outside (a request, an archive entry, a message) use
 * {@see self::within()}, which keeps it inside a directory.
 */
final class Path
{
    private function __construct() {}

    /**
     * `.` and empty segments removed, `..` resolved against what precedes it, no trailing slash: `/a//b/./c/../d/` is
     * `/a/b/d`. Above the root stays at the root (`/../a` is `/a`); a relative path keeps its leading `..`
     * (`../a/../b` is `../b`). An empty path is `.`.
     */
    public static function normalize(string $path): string
    {
        $absolute = str_starts_with($path, '/');
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments !== [] && end($segments) !== '..') {
                    array_pop($segments);
                } elseif (!$absolute) {
                    $segments[] = '..';
                }

                continue;
            }
            $segments[] = $segment;
        }
        $joined = implode('/', $segments);

        return $absolute ? '/' . $joined : ($joined === '' ? '.' : $joined);
    }

    /**
     * The parts joined with `/`, then normalized. A part that starts with `/` does not start again from the root (as
     * in Python): `join('/srv', '/etc')` is `/srv/etc`.
     */
    public static function join(string $first, string ...$rest): string
    {
        return self::normalize(implode('/', [$first, ...$rest]));
    }

    public static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/');
    }

    /**
     * The path from the directory `$from` to `$to`, both absolute: `relative('/srv/app', '/srv/data/x')` is
     * `../data/x`; the same path is `.`.
     *
     * @throws InvalidArgumentException when either path is relative
     */
    public static function relative(string $from, string $to): string
    {
        if (!self::isAbsolute($from) || !self::isAbsolute($to)) {
            throw new InvalidArgumentException('relative() takes two absolute paths');
        }
        $source = array_values(array_filter(explode('/', self::normalize($from)), static fn(string $s): bool => $s !== ''));
        $target = array_values(array_filter(explode('/', self::normalize($to)), static fn(string $s): bool => $s !== ''));
        $common = 0;
        while ($common < count($source) && $common < count($target) && $source[$common] === $target[$common]) {
            ++$common;
        }
        $path = [...array_fill(0, count($source) - $common, '..'), ...array_slice($target, $common)];

        return $path === [] ? '.' : implode('/', $path);
    }

    /**
     * `$untrusted`, a relative path from outside, joined to the directory `$root` and kept inside it: `within('/srv/files',
     * 'a/b.txt')` is `/srv/files/a/b.txt`; `../../etc/passwd`, `a/../../x` and a NUL byte are refused. The root
     * itself (`''`, `.`) is allowed. A leading `/` is taken as relative to the root, as a URL path would be.
     *
     * Lexical only: a symbolic link inside `$root` can still point outside. Where links are possible and matter, check
     * the `realpath()` of the result too.
     *
     * @throws InvalidArgumentException when `$root` is not absolute, or the path has a NUL byte or leaves the root
     */
    public static function within(string $root, string $untrusted): string
    {
        if (!self::isAbsolute($root)) {
            throw new InvalidArgumentException('within() needs an absolute root');
        }
        if (str_contains($untrusted, "\0")) {
            throw new InvalidArgumentException('a path with a NUL byte is refused');
        }
        $base = self::normalize($root);
        $relative = self::normalize(ltrim($untrusted, '/'));
        if ($relative === '..' || str_starts_with($relative, '../')) {
            throw new InvalidArgumentException('"' . Text::truncate(addcslashes($untrusted, "\0..\37\177\""), 200) . '" leaves its root directory');
        }

        return $relative === '.' ? $base : ($base === '/' ? '/' : $base . '/') . $relative;
    }
}
