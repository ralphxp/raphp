<?php

/**
 * What a typical Raphp app costs to start (plan P10.8): loading the autoloader, building the container (its logger,
 * clock, filesystem), an HttpServer with a few routes, sessions and CSRF middleware, then one request through it.
 * Each run is a fresh process; the median of 15 is printed, with the memory the process holds.
 *
 *   php tools/bench/startup.php [--runs=15]
 */

declare(strict_types=1);

if (($argv[1] ?? '') === '--once') {
    $started = hrtime(true);
    require __DIR__ . '/../../vendor/autoload.php';
    $loaded = hrtime(true);
    $config = new Raphp\Core\Config\Config('bench', 'main.php', __DIR__);
    $container = (new Raphp\Core\Container\ContainerFactory())->create($config);
    $logger = $container->get(Psr\Log\LoggerInterface::class);
    assert($logger instanceof Psr\Log\LoggerInterface);
    $built = hrtime(true);
    $server = new Raphp\Http\HttpServer($logger);
    $server->addMiddleware(new Raphp\Http\Sessions());
    $server->addMiddleware(new Raphp\Http\CsrfProtection());
    $server->route('GET', '/', static fn(): Raphp\Http\Server\Response => new Raphp\Http\Server\Response(200, [], 'home'));
    $server->route('GET', '/users/{id}', static fn(): Raphp\Http\Server\Response => new Raphp\Http\Server\Response(200, [], 'user'));
    $server->route('POST', '/login', static fn(): Raphp\Http\Server\Response => new Raphp\Http\Server\Response(200, [], 'in'));
    $server->expose('127.0.0.1:0');
    Revolt\EventLoop::queue(static function () use ($server): void {
        $server->start();
        $socket = (new Raphp\Network\SocketNetwork())->connect('tcp://' . $server->addresses()[0]);
        $socket->write("GET /users/7 HTTP/1.1\r\nHost: a\r\nConnection: close\r\n\r\n");
        while ($socket->read() !== null) {
        }
        $server->stop();
    });
    Revolt\EventLoop::run();
    $done = hrtime(true);
    $status = (string) file_get_contents('/proc/self/status');
    preg_match('/VmRSS:\s+(\d+)/', $status, $rss);
    echo json_encode([
        'autoload_ms' => ($loaded - $started) / 1e6,
        'container_ms' => ($built - $loaded) / 1e6,
        'first_request_ms' => ($done - $built) / 1e6,
        'total_ms' => ($done - $started) / 1e6,
        'peak_kib' => memory_get_peak_usage() / 1024,
        'rss_kib' => (int) ($rss[1] ?? 0),
        'classes' => count(get_declared_classes()),
    ]), "\n";

    exit(0);
}

$runs = (int) (getopt('', ['runs:'])['runs'] ?? 15);
$all = [];
for ($i = 0; $i < $runs; $i++) {
    $all[] = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --once'), true);
}
$median = static function (string $key) use ($all): float {
    $values = array_column($all, $key);
    sort($values);

    $middle = $values[intdiv(count($values), 2)];

    return is_numeric($middle) ? (float) $middle : 0.0;
};
printf(
    "median of %d: autoload %.1f ms, container and logger %.1f ms, server and first request %.1f ms, total %.1f ms; PHP peak %.0f KiB, resident %.0f KiB, %d classes\n",
    $runs,
    $median('autoload_ms'),
    $median('container_ms'),
    $median('first_request_ms'),
    $median('total_ms'),
    $median('peak_kib'),
    $median('rss_kib'),
    (int) $median('classes'),
);
