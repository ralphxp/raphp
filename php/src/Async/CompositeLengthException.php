<?php

declare(strict_types=1);

namespace Raphp\Async;

use Exception;

/** Fewer futures were given than the result needs: none to {@see awaitFirst()}, fewer than N to {@see awaitAnyN()}. */
final class CompositeLengthException extends Exception {}
