<?php

declare(strict_types=1);

namespace Raphp\Core\App;

use RuntimeException;

/** An application's files are not what the launcher expects (a routes file that is missing or returns no closure). */
final class AppException extends RuntimeException {}
