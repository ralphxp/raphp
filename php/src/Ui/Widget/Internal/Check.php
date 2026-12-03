<?php

declare(strict_types=1);

namespace Raphp\Ui\Widget\Internal;

use Raphp\Error\Text;
use Raphp\Ui\Widget\InvalidWidgetException;
use Raphp\Ui\Widget\Widget;

/**
 * The checks a widget's constructor makes, with the shim's own limits (`docs/protocol/shim-commands.md`), so a value
 * the shim would refuse fails where the widget is made, not later as an `error` event.
 *
 * @internal
 */
final class Check
{
    /** The shim's limit for a text property (`MAX_TEXT_BYTES`). */
    public const int MAX_TEXT_BYTES = 65_536;

    public const int MAX_KEY_BYTES = 256;

    public const int MAX_LABEL_BYTES = 1_024;

    /** The shim's limits on a canvas draw list (`docs/protocol/canvas.md`); the shim checks each operation. */
    public const int MAX_CANVAS_OPS = 4_096;

    public static function text(string $widget, string $name, string $text, int $maxBytes = self::MAX_TEXT_BYTES): void
    {
        if (strlen($text) > $maxBytes) {
            throw new InvalidWidgetException("{$widget}: {$name} is longer than {$maxBytes} bytes");
        }
        if (preg_match('//u', $text) !== 1) {
            throw new InvalidWidgetException("{$widget}: {$name} is not valid UTF-8");
        }
    }

    public static function number(string $widget, string $name, float $value, float $min, float $max): void
    {
        if (!is_finite($value) || $value < $min || $value > $max) {
            throw new InvalidWidgetException("{$widget}: {$name} must be a number from {$min} to {$max}");
        }
    }

    public static function common(string $widget, ?string $key, ?string $accessibleLabel, float $grow): void
    {
        if ($key !== null) {
            if ($key === '') {
                throw new InvalidWidgetException("{$widget}: key must not be empty (use null for no key)");
            }
            self::text($widget, 'key', $key, self::MAX_KEY_BYTES);
        }
        if ($accessibleLabel !== null) {
            self::text($widget, 'accessibleLabel', $accessibleLabel, self::MAX_LABEL_BYTES);
        }
        self::number($widget, 'grow', $grow, 0, 1000);
    }

    /**
     * Drops the nulls (so a child can be left out with `$busy ? new ProgressBar(...) : null`) and refuses two
     * siblings with the same key.
     *
     * @param array<array-key, Widget|null> $children
     *
     * @return list<Widget>
     */
    public static function children(string $widget, array $children): array
    {
        if (!array_is_list($children)) {
            throw new InvalidWidgetException("{$widget}: children must be a list, not an array with keys (give each child its own key instead)");
        }

        $kept = [];
        $keys = [];
        foreach ($children as $child) {
            if ($child === null) {
                continue;
            }
            $key = $child->key();
            if ($key !== null) {
                if (isset($keys[$key])) {
                    throw new InvalidWidgetException("{$widget}: two children have the key \"" . Text::truncate(addcslashes($key, "\0..\37\177\""), 32) . '"');
                }
                $keys[$key] = true;
            }
            $kept[] = $child;
        }

        return $kept;
    }
}
