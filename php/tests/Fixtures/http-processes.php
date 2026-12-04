<?php

declare(strict_types=1);

/**
 * A program with HTTP processes and a compute pool (plan P10.5): run as an HTTP process it serves `/pid` (its pid),
 * `/slow` (after 0.3 s), `/compute` (the pid of the compute worker that answered, through the master) and `/crash`
 * (ends itself). Started by `HttpProcessesTest`.
 */

use Psr\Log\NullLogger;

use function Raphp\Async\delay;

use Raphp\Http\HttpProcess;
use Raphp\Http\HttpServer;
use Raphp\Http\MasterCalls;
use Raphp\Http\Server\Response;
use Raphp\Worker\WorkerArguments;

require __DIR__ . '/../../../vendor/autoload.php';

if (!HttpProcess::isOne()) {
    fwrite(STDERR, "run as an HTTP process\n");

    exit(2);
}

/** @var \ArrayObject<string, MasterCalls> $master filled once the process is connected to its master */
$master = new \ArrayObject();
$server = new HttpServer(new NullLogger());
$server->route('GET', '/pid', static fn(): Response => new Response(200, [], (string) getmypid()));
$server->route('GET', '/slow', static function (): Response {
    delay(0.3);

    return new Response(200, [], 'slow ' . getmypid());
});
$server->route('GET', '/compute', static function () use ($master): Response {
    $calls = $master['calls'] ?? throw new \LogicException('not connected to the master yet');
    $pid = $calls->call('compute', 'pid');

    return new Response(200, [], getmypid() . ' ' . (is_int($pid) ? $pid : 'none'));
});
$server->route('GET', '/crash', static function (): never {
    exit(9);
});

/** @var list<string> $arguments */
$arguments = $_SERVER['argv'] ?? [];
exit(HttpProcess::run($server, WorkerArguments::parse($arguments), new NullLogger(), static function (MasterCalls $calls) use ($master): void {
    $master['calls'] = $calls;
}));
