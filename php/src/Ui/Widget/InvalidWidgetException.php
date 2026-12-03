<?php

declare(strict_types=1);

namespace Raphp\Ui\Widget;

use Raphp\Error\RaphpException;

/**
 * A widget was given a value the shim would refuse (a number out of range, text too long or not UTF-8, two siblings
 * with the same key). Thrown when the widget is made, so the mistake points at the line that made it.
 */
final class InvalidWidgetException extends RaphpException {}
