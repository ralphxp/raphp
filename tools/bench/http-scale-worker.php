<?php

declare(strict_types=1);

/** The compute worker of `http-scale.php`: `echo` gives back its value. */

use Psr\Log\NullLogger;
use Raphp\Rpc\HandlerRegistry;
use Raphp\Rpc\RpcRequest;
use Raphp\Worker\WorkerArguments;
use Raphp\Worker\WorkerRuntime;

require __DIR__ . '/../../vendor/autoload.php';

$handlers = new HandlerRegistry();
$handlers->register('echo', static fn(RpcRequest $request): mixed => $request->params['value'] ?? null);
/** @var list<string> $arguments */
$arguments = $_SERVER['argv'] ?? [];
exit((new WorkerRuntime(new NullLogger()))->run(WorkerArguments::parse($arguments), $handlers));
