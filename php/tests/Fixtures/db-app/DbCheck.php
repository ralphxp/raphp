<?php

declare(strict_types=1);

namespace App;

use Psr\Container\ContainerInterface;

use function Raphp\Async\async;
use function Raphp\Async\delay;

use Raphp\Core\App;
use Raphp\Core\Kernel;
use Raphp\Database\Database;
use Raphp\Http\Client\Request;
use Raphp\Http\HttpClient;
use Raphp\Supervisor\Supervisor;

/**
 * `raphp db-check` of the template database test (P11.2c): serves on a free port, uses the database through the
 * routes, prints a JSON report.
 */
final class DbCheck
{
    /** @param list<string> $arguments */
    public static function run(App $app, array $arguments): int
    {
        return $app->serve('127.0.0.1:0', static function (string $address, Kernel $kernel, ContainerInterface $container): void {
            $supervisor = $container->get(Supervisor::class);
            $db = $container->get(Database::class);
            if (!$supervisor instanceof Supervisor || !$db instanceof Database) {
                throw new \LogicException('the container has no supervisor or no database');
            }
            $supervisor->awaitReady('db');
            $db->execute('CREATE TABLE notes (id serial PRIMARY KEY, title text UNIQUE NOT NULL)');
            $client = new HttpClient();
            $report = ['workers' => \count($supervisor->pids('db'))];
            foreach (['one', 'two'] as $title) {
                $report['created'][] = $client->request(new Request("http://{$address}/notes", 'POST', $title))->getStatus();
            }
            $report['notes'] = json_decode($client->request(new Request("http://{$address}/notes"))->getBody()->buffer(), true);
            $duplicate = $client->request(new Request("http://{$address}/notes", 'POST', 'one'));
            $report['duplicate'] = $duplicate->getStatus();
            $error = json_decode($duplicate->getBody()->buffer(), true);
            $report['duplicateMessage'] = \is_array($error) ? $error['error'] ?? null : null;
            $report['duplicateState'] = \is_array($error) ? $error['sqlstate'] ?? null : null;

            $slow = async(static function () use ($client, $address): array {
                $response = $client->request(new Request("http://{$address}/slow"));

                return [$response->getStatus(), $response->getBody()->buffer()];
            });
            delay(0.1);
            $asked = microtime(true);
            $client->request(new Request("http://{$address}/notes"))->getBody()->buffer();
            $report['quickWhileSlow'] = microtime(true) - $asked;
            $report['slow'] = $slow->await();

            fwrite(STDOUT, json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            $kernel->stop(0);
        });
    }
}
