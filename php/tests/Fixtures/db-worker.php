<?php

/**
 * A database worker for the database tests (plan P11.2): `PdoHandlers` on the DSN given as `--dsn=`, and `pid`. With
 * `--broken`, `db.query` fails with an application error that is not the database's.
 */

declare(strict_types=1);

use Psr\Log\NullLogger;
use Raphp\Database\PdoHandlers;
use Raphp\Error\ApplicationException;
use Raphp\Rpc\HandlerRegistry;
use Raphp\Worker\WorkerArguments;
use Raphp\Worker\WorkerRuntime;

require __DIR__ . '/../../../vendor/autoload.php';

$arguments = WorkerArguments::parse($argv ?? []);
$handlers = new HandlerRegistry();
$handlers->register('pid', static fn(): int => (int) getmypid());
if (isset($arguments->options['broken'])) { // a worker whose queries fail with another application's error
    $handlers->register('db.query', static fn(): never => throw new ApplicationException('E_APP_BROKEN', 'not a database error', ['sqlstate' => '23505']));
} else {
    (new PdoHandlers($arguments->options['dsn'] ?? ''))->register($handlers);
}

exit((new WorkerRuntime(new NullLogger()))->run($arguments, $handlers));
