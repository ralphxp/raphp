<?php

// The application of the launcher's tests (P11.1): routes, a controller, settings with .env, a worker, a command.

declare(strict_types=1);

use Raphp\Core\App;
use Raphp\Core\App\AppWorker;
use Raphp\Http\ServerLimits;
use Raphp\Rpc\HandlerRegistry;
use Raphp\Rpc\RpcRequest;
use Raphp\Tests\Fixtures\Skeleton\SelfCheck;

return App::configure(dirname(__DIR__))
    ->withWorkers(new AppWorker('shout', static function (HandlerRegistry $handlers): void {
        $handlers->register('upper', static fn(RpcRequest $request): string => strtoupper(\is_string($request->params['text'] ?? null) ? $request->params['text'] : ''));
    }, pool: 2))
    ->withServices([ServerLimits::class => new ServerLimits(bodyBytes: 1024)])
    ->withCommand('self-check', 'serve, ask the routes, print a JSON report', SelfCheck::run(...))
    ->create();
