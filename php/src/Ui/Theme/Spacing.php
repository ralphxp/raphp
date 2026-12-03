<?php

declare(strict_types=1);

namespace Raphp\Ui\Theme;

use Raphp\Ui\Widget\Internal\Check;
use Raphp\Ui\Widget\InvalidWidgetException;

/**
 * Spacing tokens in logical pixels, for a screen's `gap` and `padding`: `new Column(gap: $theme->spacing->small)`.
 * One scale used everywhere keeps screens consistent and lets a theme make them denser or roomier.
 */
final readonly class Spacing
{
    /**
     * @throws InvalidWidgetException when a value is not from 0 to 10,000 (the shim's limit for a gap or padding)
     */
    public function __construct(
        public float $xsmall = 4,
        public float $small = 8,
        public float $medium = 12,
        public float $large = 16,
        public float $xlarge = 24,
    ) {
        foreach (['xsmall' => $xsmall, 'small' => $small, 'medium' => $medium, 'large' => $large, 'xlarge' => $xlarge] as $name => $value) {
            Check::number('Spacing', $name, $value, 0, 10_000);
        }
    }
}
