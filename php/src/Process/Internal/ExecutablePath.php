<?php

declare(strict_types=1);

namespace Raphp\Process\Internal;

use FFI;
use FFI\Exception as FfiException;

/**
 * The full path of the running program, per system (plan P10.13): `/proc/self/exe` on Linux, `_NSGetExecutablePath`
 * on macOS, `GetModuleFileNameW` on Windows; `PHP_BINARY` when the system call is not available. Inside a standalone
 * binary `PHP_BINARY` is empty, so there the system call is the only way.
 *
 * @internal
 */
final class ExecutablePath
{
    private function __construct() {}

    /** @return ?string the path, or null when it cannot be told */
    public static function find(string $system = PHP_OS_FAMILY, string $binary = PHP_BINARY): ?string
    {
        $path = match ($system) {
            'Linux' => self::link('/proc/self/exe'),
            'Darwin' => self::darwin(),
            'Windows' => self::windows(),
            'BSD' => self::link('/proc/curproc/file'),
            default => null,
        };

        return $path ?? ($binary !== '' ? $binary : null);
    }

    private static function link(string $link): ?string
    {
        $path = @readlink($link);

        return $path === false ? null : $path;
    }

    private static function darwin(): ?string
    {
        $c = self::ffi('int _NSGetExecutablePath(char *buf, uint32_t *bufsize);', null);
        if ($c === null) {
            return null;
        }
        $size = $c->new('uint32_t[1]');
        $size[0] = 4096;
        $buffer = $c->new('char[4096]');
        if ($c->_NSGetExecutablePath($buffer, $size) !== 0) {
            return null;
        }
        $path = FFI::string($buffer);
        $real = realpath($path); // the call may give a path through symbolic links or with ./

        return $real === false ? $path : $real;
    }

    private static function windows(): ?string
    {
        $c = self::ffi('unsigned long GetModuleFileNameW(void *module, uint16_t *name, unsigned long size);', 'kernel32.dll');
        if ($c === null) {
            return null;
        }
        $buffer = $c->new('uint16_t[32768]');
        $length = $c->GetModuleFileNameW(null, $buffer, 32768);
        if ($length === 0 || $length >= 32768) {
            return null;
        }
        $units = [];
        for ($i = 0; $i < $length; ++$i) {
            $unit = $buffer[$i];
            $units[] = is_int($unit) ? $unit : 0xFFFD;
        }

        return self::utf8($units);
    }

    /**
     * UTF-16 code units as UTF-8 (without mbstring, which a standalone binary may lack).
     *
     * @param list<int> $units
     */
    public static function utf8(array $units): string
    {
        $text = '';
        for ($i = 0, $count = count($units); $i < $count; ++$i) {
            $code = $units[$i];
            $next = $i + 1 < $count ? $units[$i + 1] : 0;
            if ($code >= 0xD800 && $code <= 0xDBFF && $next >= 0xDC00 && $next <= 0xDFFF) {
                $code = 0x10000 + (($code - 0xD800) << 10) + ($next - 0xDC00);
                ++$i;
            }
            $text .= self::encode($code);
        }

        return $text;
    }

    private static function encode(int $code): string
    {
        return match (true) {
            $code < 0x80 => chr($code & 0x7F),
            $code < 0x800 => chr((0xC0 | $code >> 6) & 0xFF) . chr(0x80 | $code & 0x3F),
            $code < 0x10000 => chr((0xE0 | $code >> 12) & 0xFF) . chr(0x80 | $code >> 6 & 0x3F) . chr(0x80 | $code & 0x3F),
            default => chr((0xF0 | $code >> 18) & 0xFF) . chr(0x80 | $code >> 12 & 0x3F) . chr(0x80 | $code >> 6 & 0x3F) . chr(0x80 | $code & 0x3F),
        };
    }

    private static function ffi(string $declaration, ?string $library): ?FFI
    {
        if (!extension_loaded('ffi')) {
            return null;
        }
        try {
            return FFI::cdef($declaration, $library);
        } catch (FfiException) {
            return null;
        }
    }
}
