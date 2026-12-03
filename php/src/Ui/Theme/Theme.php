<?php

declare(strict_types=1);

namespace Raphp\Ui\Theme;

use Raphp\Ui\Widget\Internal\Check;
use Raphp\Ui\Widget\InvalidWidgetException;

/**
 * The look of an application (`docs/protocol/theme.md`): the colors the shim draws the widgets with, the font family
 * of the windows' text, and spacing tokens for screens. `new Theme()` is the light look; `Theme::dark()` the dark
 * one; either takes named arguments for the tokens to change:
 *
 * ```php
 * $light = new Theme(accent: '#C0392B');
 * $dark = Theme::dark(accent: '#E5534B');
 * ```
 *
 * Colors are `#RRGGBB` or `#RRGGBBAA`. `fontFamily` null is the system's sans-serif; a family the system does not
 * have falls back to it. The headless backend always uses its bundled font (D54).
 */
final readonly class Theme
{
    /** The shim's names for the colors, by the property that holds each. */
    private const array SHIM_NAMES = [
        'background' => 'background',
        'text' => 'text',
        'textDisabled' => 'text_disabled',
        'placeholder' => 'placeholder',
        'button' => 'button',
        'buttonHover' => 'button_hover',
        'buttonPressed' => 'button_pressed',
        'border' => 'border',
        'borderHover' => 'border_hover',
        'accent' => 'accent',
        'track' => 'track',
    ];

    /**
     * @param string $background a window's background, and the inside of inputs, check boxes and menus
     * @param string $accent the focus ring, progress, a checked box, the selection
     * @param string $track the empty part of a progress bar
     *
     * @throws InvalidWidgetException when a color is not `#RRGGBB` or `#RRGGBBAA`, or the family name is not valid
     */
    public function __construct(
        public ColorScheme $scheme = ColorScheme::Light,
        public string $background = '#FFFFFF',
        public string $text = '#202020',
        public string $textDisabled = '#9A9A9A',
        public string $placeholder = '#8A8A8A',
        public string $button = '#E6E6E6',
        public string $buttonHover = '#D8D8D8',
        public string $buttonPressed = '#C4C4C4',
        public string $border = '#B4B4B4',
        public string $borderHover = '#808080',
        public string $accent = '#2D6CDF',
        public string $track = '#DCDCDC',
        public ?string $fontFamily = null,
        public Spacing $spacing = new Spacing(),
    ) {
        foreach (array_keys(self::SHIM_NAMES) as $name) {
            $color = $this->{$name};
            if (preg_match('/\A#(?:[0-9A-Fa-f]{6}|[0-9A-Fa-f]{8})\z/', $color) !== 1) {
                throw new InvalidWidgetException("Theme: {$name} must be \"#RRGGBB\" or \"#RRGGBBAA\"");
            }
        }
        if ($fontFamily !== null) {
            if (trim($fontFamily) === '' || preg_match('/[\x00-\x1F\x7F]/', $fontFamily) === 1) {
                throw new InvalidWidgetException('Theme: fontFamily must be a family name with no control characters, or null');
            }
            Check::text('Theme', 'fontFamily', $fontFamily, 256);
        }
    }

    /**
     * The dark look, with any token changed by name.
     *
     * @throws InvalidWidgetException when a value is not valid
     */
    public static function dark(
        string $background = '#1E1E1E',
        string $text = '#E6E6E6',
        string $textDisabled = '#6E6E6E',
        string $placeholder = '#8A8A8A',
        string $button = '#3A3A3A',
        string $buttonHover = '#454545',
        string $buttonPressed = '#525252',
        string $border = '#5A5A5A',
        string $borderHover = '#8A8A8A',
        string $accent = '#4C8DF6',
        string $track = '#3A3A3A',
        ?string $fontFamily = null,
        Spacing $spacing = new Spacing(),
    ): self {
        return new self(ColorScheme::Dark, $background, $text, $textDisabled, $placeholder, $button, $buttonHover, $buttonPressed, $border, $borderHover, $accent, $track, $fontFamily, $spacing);
    }

    /**
     * The `app.theme` command that makes the shim draw with this theme (`docs/protocol/theme.md`).
     *
     * @return array{op: 'app.theme', colors: array<string, string>, font_family: ?string}
     */
    public function toCommand(): array
    {
        $colors = [];
        foreach (self::SHIM_NAMES as $property => $name) {
            $color = $this->{$property};
            $colors[$name] = $color;
        }

        return ['op' => 'app.theme', 'colors' => $colors, 'font_family' => $this->fontFamily];
    }
}
