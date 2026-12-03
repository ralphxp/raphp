<?php

/**
 * The worker's role: it checks and hashes passwords (Argon2id), so the server's event loop never waits on them. The
 * supervisor starts it as this same program again with `--role=worker`; `main.php` hands over to this file.
 */

declare(strict_types=1);

use Raphp\Auth\SodiumPasswordHasher;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Rpc\HandlerRegistry;
use Raphp\Worker\WorkerArguments;
use Raphp\Worker\WorkerRuntime;

try {
    $arguments = WorkerArguments::parse($argv ?? []);
} catch (InvalidArgumentException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");

    exit(2);
}

$handlers = new HandlerRegistry();
(new SodiumPasswordHasher())->register($handlers);

exit((new WorkerRuntime((new LoggerFactory())->create(LogLevel::Warning, channel: $arguments->name)))->run($arguments, $handlers));
