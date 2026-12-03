<?php

declare(strict_types=1);

namespace Raphp\Ui\Widget;

/**
 * What a widget is for, independent of how it looks (FRAMEWORK 8.10). Every widget has one from the start so that
 * accessibility, when it is built, has the data it needs. The names follow AccessKit's roles where one fits.
 */
enum Role: string
{
    case Group = 'group';
    case ScrollView = 'scroll_view';
    case Label = 'label';
    case Button = 'button';
    case CheckBox = 'check_box';
    case TextInput = 'text_input';
    case ProgressIndicator = 'progress_indicator';
    case Canvas = 'canvas';
}
