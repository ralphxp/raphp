<?php

declare(strict_types=1);

namespace Raphp\Ui\Batch;

use Raphp\Error\RaphpException;

/**
 * A group of commands cannot become a batch: it is larger than a batch may be (a group is never split, its commands
 * must take effect together), or it cannot be encoded as JSON (text that is not UTF-8, a value JSON cannot hold).
 * Thrown when the group is queued, so the mistake points at whoever queued it.
 */
final class InvalidBatchException extends RaphpException {}
