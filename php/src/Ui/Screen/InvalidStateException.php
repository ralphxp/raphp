<?php

declare(strict_types=1);

namespace Raphp\Ui\Screen;

use Raphp\Error\RaphpException;

/**
 * A screen's state class does not have the shape `ScreenState` needs, or a change names a property it does not have
 * or gives one a value of the wrong type.
 */
final class InvalidStateException extends RaphpException {}
