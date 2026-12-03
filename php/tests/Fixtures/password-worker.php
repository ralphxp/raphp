<?php

/**
 * A worker that hashes passwords (plan P9.6), for the authentication tests: a {@see SodiumPasswordHasher} with the
 * settings of `--ops=<n>` and `--memory=<bytes>`. A timer of 60 seconds ends it whatever happens.
 */

declare(strict_types=1);

use Psr\Log\NullLogger;
use Raphp\Auth\SodiumPasswordHasher;
use Raphp\Rpc\HandlerRegistry;
use Raphp\Worker\WorkerArguments;
use Raphp\Worker\WorkerRuntime;
use Revolt\EventLoop;

require __DIR__ . '/../../../vendor/autoload.php';

$arguments = WorkerArguments::parse($argv ?? []);
$ops = (int) ($arguments->options['ops'] ?? SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE);
$memory = (int) ($arguments->options['memory'] ?? SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE);

$handlers = new HandlerRegistry();
(new SodiumPasswordHasher($ops, $memory))->register($handlers);

EventLoop::unreference(EventLoop::delay(60.0, static function (): never {
    exit(1);
}));

exit((new WorkerRuntime(new NullLogger()))->run($arguments, $handlers));
