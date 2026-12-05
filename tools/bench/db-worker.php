<?php

/**
 * A database worker of the read-only benchmark (plan P11.3): `PdoHandlers` on the DSN given as `--dsn=`, started by
 * `http-target.php --mode=raphp --dsn=...`.
 */

declare(strict_types=1);

use Psr\Log\NullLogger;
use Raphp\Database\PdoHandlers;
use Raphp\Rpc\HandlerRegistry;
use Raphp\Worker\WorkerArguments;
use Raphp\Worker\WorkerRuntime;

require __DIR__ . '/../../vendor/autoload.php';

$arguments = WorkerArguments::parse($argv ?? []);
$handlers = new HandlerRegistry();
(new PdoHandlers($arguments->options['dsn'] ?? ''))->register($handlers);

exit((new WorkerRuntime(new NullLogger()))->run($arguments, $handlers));
