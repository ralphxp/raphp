<?php

declare(strict_types=1);

namespace Raphp\Tests\Fixtures\Skeleton;

use Psr\Container\ContainerInterface;
use Raphp\Core\App;
use Raphp\Core\Kernel;
use Raphp\Http\Client\Request;
use Raphp\Http\HttpClient;
use Raphp\Supervisor\Supervisor;

/** `raphp self-check`: serves on a free port, asks the routes once the workers are ready, prints what it got. */
final class SelfCheck
{
    /** @param list<string> $arguments */
    public static function run(App $app, array $arguments): int
    {
        return $app->serve('127.0.0.1:0', static function (string $address, Kernel $kernel, ContainerInterface $container) use ($arguments): void {
            $supervisor = $container->get(Supervisor::class);
            if ($supervisor instanceof Supervisor) {
                $supervisor->awaitReady('shout');
            }
            $client = new HttpClient();
            $report = ['arguments' => $arguments];
            foreach (['/', '/greet/ada'] as $path) {
                $response = $client->request(new Request("http://{$address}{$path}"));
                $report[$path] = [$response->getStatus(), $response->getBody()->buffer()];
            }
            $large = $client->request(new Request("http://{$address}/echo", 'POST', str_repeat('x', 2048)));
            $report['POST /echo 2 KiB'] = $large->getStatus();
            fwrite(STDOUT, json_encode($report, JSON_UNESCAPED_SLASHES) . "\n");
            $kernel->stop(0);
        });
    }
}
