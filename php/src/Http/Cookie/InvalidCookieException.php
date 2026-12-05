<?php

declare(strict_types=1);

namespace Raphp\Http\Cookie;

/** A cookie name or value that cannot go in a `cookie` or `set-cookie` line (plan P10.11). */
final class InvalidCookieException extends \InvalidArgumentException {}
