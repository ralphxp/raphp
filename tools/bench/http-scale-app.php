<?php

declare(strict_types=1);

/**
 * The app `http-scale.php` measures (plan P10.5c): run as an HTTP process, `/hello` answers 17 bytes of JSON (as
 * `http-target.php` does), and `/relay?n=N` times N calls to the master's `compute` pool through the master.
 */

use Psr\Log\NullLogger;
use Raphp\Http\HttpProcess;
use Raphp\Http\HttpServer;
use Raphp\Http\MasterCalls;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Http\ServerLimits;
use Raphp\Worker\WorkerArguments;

require __DIR__ . '/../../vendor/autoload.php';

/** @var \ArrayObject<string, MasterCalls> $master */
$master = new \ArrayObject();
$server = new HttpServer(new NullLogger(), new ServerLimits(compression: false));
$server->route('GET', '/hello', static fn(): Response => new Response(200, ['content-type' => 'application/json'], '{"hello":"world"}'));
$server->route('GET', '/relay', static function (Request $request) use ($master): Response {
    $calls = $master['calls'] ?? throw new \LogicException('not connected yet');
    $n = max(1, (int) ($request->getQueryParameter('n') ?? '1000'));
    $started = hrtime(true);
    for ($i = 0; $i < $n; $i++) {
        $calls->call('compute', 'echo', ['value' => $i]);
    }

    return new Response(200, [], sprintf('%.1f', (hrtime(true) - $started) / 1e3 / $n));
});

/** @var list<string> $arguments */
$arguments = $_SERVER['argv'] ?? [];
exit(HttpProcess::run($server, WorkerArguments::parse($arguments), new NullLogger(), static function (MasterCalls $calls) use ($master): void {
    $master['calls'] = $calls;
}));
