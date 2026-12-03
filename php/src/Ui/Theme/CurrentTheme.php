<?php

declare(strict_types=1);

namespace Raphp\Ui\Theme;

/**
 * The theme an application is drawn with right now, for screens that need its tokens (spacing for gaps, colors for
 * a canvas). Give it to a screen when making it; the application changes what it holds when the desktop switches
 * between light and dark, and renders every window again, so a `build()` that reads it follows.
 *
 * ```php
 * $app->open(new FilesScreen($app->currentTheme(), $files));
 * // in build(): new Column(gap: $this->theme->get()->spacing->small, ...)
 * ```
 */
final class CurrentTheme
{
    public function __construct(private Theme $theme) {}

    public function get(): Theme
    {
        return $this->theme;
    }

    /** @internal the application's, when the theme changes */
    public function set(Theme $theme): void
    {
        $this->theme = $theme;
    }
}
