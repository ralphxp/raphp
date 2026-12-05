<?php

declare(strict_types=1);

namespace Raphp\View;

use Raphp\Error\RaphpException;

/**
 * A view that cannot be rendered (plan P11.5): it is not there, it does not compile (at start), or it threw. The
 * message names the view's file and line; the cause is the previous exception.
 */
final class ViewException extends RaphpException {}
