<?php

declare(strict_types=1);

namespace Raphp\Database;

use RuntimeException;

/**
 * A mistake in the migrations (plan P11.8), found before the database is changed: a file that is not a migration, a
 * folder that is not there, a migration to undo with no file or no `-- down` part.
 */
final class MigrationException extends RuntimeException {}
