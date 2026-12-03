<?php

declare(strict_types=1);

namespace Raphp\Ui\Theme;

/** Light or dark: which variant a theme is, and what the desktop asks for. */
enum ColorScheme: string
{
    case Light = 'light';
    case Dark = 'dark';
}
