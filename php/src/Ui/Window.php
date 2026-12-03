<?php

declare(strict_types=1);

namespace Raphp\Ui;

use Raphp\Ui\Widget\Internal\Check;
use Raphp\Ui\Widget\InvalidWidgetException;

/**
 * How a window opens: its title and its size in logical pixels (`shim-commands.md`, `window.create`). The window
 * system may give it another size; the shim reports the one it got.
 */
final readonly class Window
{
    /** The shim's limits: a title of at most 1 KiB, sizes from 1 to 100,000. */
    public const int MAX_TITLE_BYTES = 1_024;

    public const float MAX_SIZE = 100_000;

    /**
     * @throws InvalidWidgetException when the title is too long or not UTF-8, or a size is out of range
     */
    public function __construct(
        public string $title = '',
        public float $width = 800,
        public float $height = 600,
    ) {
        Check::text('Window', 'title', $title, self::MAX_TITLE_BYTES);
        Check::number('Window', 'width', $width, 1, self::MAX_SIZE);
        Check::number('Window', 'height', $height, 1, self::MAX_SIZE);
    }
}
