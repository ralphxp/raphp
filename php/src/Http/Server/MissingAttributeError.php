<?php

declare(strict_types=1);

namespace Raphp\Http\Server;

/** A request attribute was read that no middleware set: a programming error. */
final class MissingAttributeError extends \Error {}
