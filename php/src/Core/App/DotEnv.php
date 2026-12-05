<?php

declare(strict_types=1);

namespace Raphp\Core\App;

use Raphp\Core\Config\InvalidConfigException;

/**
 * A strict reader of `.env` files (D99): one `KEY=value` a line, nothing that runs or expands.
 *
 * - Blank lines and lines starting with `#` are skipped.
 * - A key is a letter or `_`, then letters, digits and `_`; a key given twice is refused.
 * - A value is unquoted (trimmed; ` #` starts a comment), in single quotes (taken as written), or in double quotes
 *   (`\n`, `\t`, `\"` and `\\` are escapes; nothing else is). Nothing may follow a closing quote but a comment.
 * - `$` is an ordinary character everywhere: there is no interpolation and no command substitution.
 * - `export KEY=value` is refused rather than half understood: the file is not a shell script.
 *
 * Problems name the file and the line, never a value: a value may be a secret.
 */
final class DotEnv
{
    private function __construct() {}

    /**
     * @return array<string, string>
     *
     * @throws InvalidConfigException when a line is not understood or a key is given twice
     */
    public static function parse(string $contents, string $source = '.env'): array
    {
        if (str_starts_with($contents, "\u{FEFF}")) {
            $contents = substr($contents, 3);
        }
        $values = [];
        $problems = [];
        $lines = preg_split('/\r\n|\n|\r/', $contents);
        foreach ($lines === false ? [] : $lines as $index => $line) {
            $number = $index + 1;
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            if (preg_match('/\A([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)\z/s', $trimmed, $match) !== 1) {
                $problems[] = str_starts_with($trimmed, 'export ')
                    ? "line {$number}: `export` is not part of a .env file; write KEY=value"
                    : "line {$number}: not KEY=value (a key is a letter or _, then letters, digits and _)";

                continue;
            }
            [, $key, $raw] = $match;
            $value = self::value($raw);
            if ($value === null) {
                $problems[] = "line {$number}: the value of {$key} is not understood (an unclosed quote, or something after the closing one)";

                continue;
            }
            if (\array_key_exists($key, $values)) {
                $problems[] = "line {$number}: {$key} is given twice";

                continue;
            }
            $values[$key] = $value;
        }
        if ($problems !== []) {
            throw InvalidConfigException::because($source, $problems);
        }

        return $values;
    }

    /**
     * Reads a `.env` file; an absent file is no values.
     *
     * @return array<string, string>
     *
     * @throws InvalidConfigException when the file cannot be read or is not valid
     */
    public static function load(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }
        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw InvalidConfigException::because($path, ['the file cannot be read']);
        }

        return self::parse($contents, $path);
    }

    /** The value written after `=`, or null when it is not understood. */
    private static function value(string $raw): ?string
    {
        if ($raw === '') {
            return '';
        }
        $quote = $raw[0];
        if ($quote === "'") {
            $end = strpos($raw, "'", 1);

            return $end === false || !self::onlyComment(substr($raw, $end + 1)) ? null : substr($raw, 1, $end - 1);
        }
        if ($quote === '"') {
            $value = '';
            $length = \strlen($raw);
            for ($i = 1; $i < $length; ++$i) {
                $char = $raw[$i];
                if ($char === '\\' && $i + 1 < $length) {
                    $next = $raw[++$i];
                    $value .= match ($next) {
                        'n' => "\n",
                        't' => "\t",
                        '"', '\\' => $next,
                        default => '\\' . $next,
                    };

                    continue;
                }
                if ($char === '"') {
                    return self::onlyComment(substr($raw, $i + 1)) ? $value : null;
                }
                $value .= $char;
            }

            return null;
        }
        $comment = preg_match('/\s#/', $raw, $found, PREG_OFFSET_CAPTURE) === 1 ? $found[0][1] : null;

        return rtrim($comment === null ? $raw : substr($raw, 0, $comment));
    }

    private static function onlyComment(string $rest): bool
    {
        $rest = trim($rest);

        return $rest === '' || str_starts_with($rest, '#');
    }
}
