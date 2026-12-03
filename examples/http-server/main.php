<?php

/**
 * http-server: a small JSON API, a few static files and a WebSocket feed, with the heavy work in worker processes
 * (plan P7.5).
 *
 *   php examples/http-server/main.php [--listen=127.0.0.1:8080] [--workers=2] [--allow-crash] [--self-check]
 *                                     [--tls | --tls-cert=FILE --tls-key=FILE]
 *
 * --listen       the address to listen on (default 127.0.0.1:8080; port 0 picks a free one). Loopback by default:
 *                listening on another address puts the server on that network, which is your decision to make.
 * --workers      how many worker processes count primes (1 to 8, default 2)
 * --allow-crash  enable POST /api/crash, which makes a worker kill itself during the request (to see the recovery)
 * --tls          serve HTTPS (and wss://) with a self-signed certificate made at start for localhost, 127.0.0.1 and
 *                ::1, in a private temporary directory removed at the end (plan P8.1). A browser warns about it.
 * --tls-cert, --tls-key  serve HTTPS with this certificate (PEM, its chain after it) and key
 * --self-check   start, call this server's own pages, API and feed over loopback (a worker crash included), print the
 *                result as JSON and end: 0 when every check passed, 1 when one did not. Implies --allow-crash, one
 *                worker and a free port.
 *
 * Prints `listening on http://ADDRESS` (or `https://`) on stdout once it serves; logs go to stderr. Ctrl-C stops it in order: no new
 * connections, requests in flight answered, feed connections closed (1001), then the workers. Exit code 130.
 *
 * The same file is also the worker: the supervisor starts it again with `--role=worker` (one entry for a phar or a
 * standalone binary, P6.4).
 */

declare(strict_types=1);

use Raphp\Core\Kernel;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Examples\HttpServer\Api;
use Raphp\Examples\HttpServer\CountRequests;
use Raphp\Examples\HttpServer\Feed;
use Raphp\Examples\HttpServer\SelfCheck;
use Raphp\Examples\HttpServer\StaticFiles;
use Raphp\Examples\HttpServer\Stats;
use Raphp\Http\HttpServer;
use Raphp\Http\ServerLimits;
use Raphp\Network\SelfSignedCertificate;
use Raphp\Network\Tls;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Supervisor\RestartPolicy;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;
use Raphp\WebSocket\WebSocketEndpoint;
use Raphp\Worker\WorkerArguments;

require __DIR__ . '/../../vendor/autoload.php';

// One program, two roles: the supervisor starts workers as this same program with `--role=worker`.
if (WorkerArguments::isWorker($argv ?? [])) {
    require __DIR__ . '/worker.php'; // exits

    exit(1);
}

$listen = '127.0.0.1:8080';
$workers = 2;
$allowCrash = false;
$selfCheck = false;
$tls = false;
$certificateFile = $keyFile = null;
foreach (array_slice($argv ?? [], 1) as $argument) {
    if (str_starts_with($argument, '--listen=')) {
        $listen = substr($argument, 9);
    } elseif (preg_match('/\A--workers=([1-8])\z/', $argument, $match) === 1) {
        $workers = (int) $match[1];
    } elseif ($argument === '--allow-crash') {
        $allowCrash = true;
    } elseif ($argument === '--tls') {
        $tls = true;
    } elseif (str_starts_with($argument, '--tls-cert=')) {
        $certificateFile = substr($argument, 11);
    } elseif (str_starts_with($argument, '--tls-key=')) {
        $keyFile = substr($argument, 10);
    } elseif ($argument === '--self-check') {
        $selfCheck = $allowCrash = true;
        $listen = '127.0.0.1:0';
        $workers = 1; // so the request after the crash has to be answered by the replacement
    } else {
        $listen = null;   // the usage below
        break;
    }
}
// --tls or a certificate of your own, not both; a certificate with its key.
if ($listen === null || ($tls && $certificateFile !== null) || (($certificateFile === null) !== ($keyFile === null))) {
    fwrite(STDERR, "usage: main.php [--listen=HOST:PORT] [--workers=1..8] [--allow-crash] [--self-check] [--tls | --tls-cert=FILE --tls-key=FILE]\n");

    exit(2);
}

$phar = Phar::running(false);
$logger = (new LoggerFactory())->create(LogLevel::Info, channel: 'master');

$supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), $logger), $logger);
$supervisor->register(new WorkerDefinition(
    Api::WORKER,
    (new SelfCommand())->resolve($phar !== '' ? $phar : __FILE__),
    pool: $workers,
    restart: new RestartPolicy(initialDelay: 0.2),
));

$stats = new Stats();
$feed = new Feed($stats);
$api = new Api($supervisor, $feed, $stats, $logger);
$files = StaticFiles::load(__DIR__ . '/public'); // before the server starts: no file is read during a request

$server = new HttpServer($logger, new ServerLimits(bodyBytes: 4 * 1024));
$server->addMiddleware(new CountRequests($stats));
$server->route('GET', '/', $files->serve(...));
$server->route('GET', '/static/{name}', $files->serve(...));
$server->route('GET', '/api/health', $api->health(...));
$server->route('POST', '/api/primes', $api->primes(...));
if ($allowCrash) {
    $server->route('POST', '/api/crash', $api->crash(...));
}
$server->websocket('/feed', new WebSocketEndpoint($logger, $feed->handle(...)));
// TLS: a certificate of the user's, or one made now in a private directory (removed at shutdown).
$temporary = null;
$clientTls = null;   // the self-check's trust: the system's CAs, or the self-signed certificate made here
if ($tls) {
    $temporary = sys_get_temp_dir() . '/raphp-http-server-' . bin2hex(random_bytes(6));
    mkdir($temporary, 0o700);
    $made = SelfSignedCertificate::create($temporary);
    [$certificateFile, $keyFile] = [$made->getCertFile(), $made->getKeyFile()];
    $clientTls = Tls::client($certificateFile);
}
try {
    $serverTls = $certificateFile !== null && $keyFile !== null ? Tls::server($certificateFile, $keyFile) : null;
} catch (Raphp\Network\NetworkException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");

    exit(2);
}
$server->expose($listen, $serverTls);

$kernel = new Kernel($logger);
// Hooks run last-registered first: the server stops (requests answered, feed closed), then the feed's timer, then the
// workers, which may still be finishing a job a request was waiting for.
$kernel->onShutdown(static fn() => $supervisor->stop(), 'workers');
$kernel->onShutdown($feed->stop(...), 'feed');
$server->attach($kernel);
if ($temporary !== null) {
    $kernel->onShutdown(static function () use ($temporary): void {
        $files = glob($temporary . '/*');
        array_map(unlink(...), $files === false ? [] : $files);
        rmdir($temporary);
    }, 'certificate');
}

$scheme = $serverTls === null ? 'http' : 'https';

exit($kernel->run(static function (Kernel $kernel) use ($supervisor, $server, $feed, $selfCheck, $logger, $scheme, $clientTls): void {
    $supervisor->start();
    $server->start();
    $feed->start();
    $address = $server->addresses()[0];
    fwrite(STDOUT, "listening on {$scheme}://{$address}\n");
    if (!$selfCheck) {
        $kernel->awaitStop();

        return;
    }
    $supervisor->awaitReady(Api::WORKER);
    $report = (new SelfCheck("{$scheme}://{$address}", $clientTls))->run();
    fwrite(STDOUT, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    $logger->info('self-check ' . ($report['passed'] ? 'passed' : 'FAILED'));
    $kernel->stop($report['passed'] ? 0 : Kernel::EXIT_ERROR);
}));
