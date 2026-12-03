<?php

declare(strict_types=1);

namespace Raphp\Ui\Theme;

/** Which theme an application uses: the one the desktop's light or dark setting asks for, or always one of them. */
enum ThemeMode: string
{
    case System = 'system';
    case Light = 'light';
    case Dark = 'dark';
}
