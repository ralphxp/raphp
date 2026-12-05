<?php

/**
 * A server to measure (plan P10.1), in one of three layers, so the cost of each shows as the difference:
 *
 *   php tools/bench/http-target.php --mode=raw|amp|raphp [--listen=127.0.0.1:0] [--dsn=DSN --db-workers=4]
 *
 * raw    Revolt and a listening socket only: reads a request up to its blank line, answers it, keeps the connection.
 *        No HTTP parsing to speak of. The floor that any server on this loop pays.
 * amp    Amp's HTTP server with a bare request handler, set up as Raphp sets it up (limits, TCP_NODELAY).
 * raphp  Raphp's `HttpServer` with its router and error boundary, no other middleware.
 *
 * Endpoints, the same in every mode:
 *   GET /hello        17 bytes of JSON
 *   GET /wait?ms=N    the same after N milliseconds (default 50), without blocking the loop
 *   GET /cpu?n=N      the SHA-256 of a 64-byte block chained N times (default 2000), as hex
 *   GET /db           20 rows of the table `items` from a random place, as JSON (plan P11.3; raphp mode with --dsn
 *                     only): the query runs in a pool of database workers (`Raphp\Database`), --db-workers of them
 *
 * Prints `READY <address> <pid>` on stdout once it listens. SIGTERM or SIGINT end it (Ctrl+C on Windows). Runs on
 * Linux, macOS and Windows.
 */

declare(strict_types=1);

use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Driver\DefaultHttpDriverFactory;
use Amp\Http\Server\Request as AmpRequest;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response as AmpResponse;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\BindContext;
use Psr\Log\NullLogger;

use function Raphp\Async\delay;

use Raphp\Database\Database;
use Raphp\Http\HttpServer;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Http\ServerLimits;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;
use Revolt\EventLoop;

require __DIR__ . '/../../vendor/autoload.php';

$mode = 'raphp';
$listen = '127.0.0.1:0';
$dsn = null;
$dbWorkers = 4;
foreach (array_slice($argv ?? [], 1) as $argument) {
    if (str_starts_with($argument, '--mode=')) {
        $mode = substr($argument, 7);
    } elseif (str_starts_with($argument, '--listen=')) {
        $listen = substr($argument, 9);
    } elseif (str_starts_with($argument, '--dsn=')) {
        $dsn = substr($argument, 6);
    } elseif (str_starts_with($argument, '--db-workers=')) {
        $dbWorkers = max(1, (int) substr($argument, 13));
    } else {
        fwrite(STDERR, "usage: http-target.php --mode=raw|amp|raphp [--listen=HOST:PORT] [--dsn=DSN --db-workers=N]\n");

        exit(2);
    }
}

const HELLO = '{"hello":"world"}';

/** The query of GET /db, the same for PHP-FPM's script (http-compare.php). */
const ITEMS = 'SELECT id, name, price FROM items WHERE id > ? ORDER BY id LIMIT 20';

function waitMs(string $query): float
{
    parse_str($query, $values);
    $ms = $values['ms'] ?? 50;

    return is_numeric($ms) ? max(0.0, min(10_000.0, (float) $ms)) / 1000 : 0.05;
}

function cpuWork(string $query): string
{
    parse_str($query, $values);
    $n = $values['n'] ?? 2000;
    $n = is_numeric($n) ? max(1, min(1_000_000, (int) $n)) : 2000;
    $hash = str_repeat("\0", 64);
    for ($i = 0; $i < $n; ++$i) {
        $hash = hash('sha256', $hash);
    }

    return $hash;
}

/** @return array{int, string} status and body for a path and query; used by every mode */
function answer(string $path, string $query): array
{
    return match ($path) {
        '/hello' => [200, HELLO],
        '/wait' => (static function () use ($query): array {
            delay(waitMs($query));

            return [200, HELLO];
        })(),
        '/cpu' => [200, cpuWork($query)],
        default => [404, 'not found'],
    };
}

$stop = null;
$start = null;

if ($mode === 'raw') {
    $server = stream_socket_server('tcp://' . $listen, $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['socket' => ['backlog' => 1024, 'tcp_nodelay' => true]]));
    if ($server === false) {
        fwrite(STDERR, "cannot listen on {$listen}: {$errstr}\n");

        exit(1);
    }
    stream_set_blocking($server, false);
    $address = (string) stream_socket_get_name($server, false);
    $start = static fn(): string => $address;
    EventLoop::onReadable($server, static function (string $watcher, $server): void {
        $client = @stream_socket_accept($server, 0);
        if ($client === false) {
            return;
        }
        stream_set_blocking($client, false);
        $buffer = '';
        EventLoop::onReadable($client, static function (string $watcher, $client) use (&$buffer): void {
            $chunk = @fread($client, 65536);
            if ($chunk === false || ($chunk === '' && feof($client))) {
                EventLoop::cancel($watcher);
                fclose($client);

                return;
            }
            $buffer .= $chunk;
            while (($end = strpos($buffer, "\r\n\r\n")) !== false) {
                $head = substr($buffer, 0, $end);
                $buffer = substr($buffer, $end + 4);
                $lineEnd = strpos($head, "\r\n");
                $target = explode(' ', $lineEnd === false ? $head : substr($head, 0, $lineEnd))[1] ?? '/';
                $path = (string) parse_url($target, PHP_URL_PATH);
                $query = (string) parse_url($target, PHP_URL_QUERY);
                $respond = static function () use ($client, $path, $query): void {
                    [$status, $body] = answer($path, $query);
                    if (!is_resource($client)) {
                        return; // the client went away while the answer was being made
                    }
                    @fwrite($client, "HTTP/1.1 {$status} OK\r\ncontent-type: application/json\r\ncontent-length: " . strlen($body) . "\r\n\r\n" . $body);
                };
                if ($path === '/wait') {
                    EventLoop::queue(static fn() => $respond()); // in a fiber of its own, as delay() needs
                } else {
                    $respond();
                }
            }
        });
    });
    $stop = static function () use ($server): void {
        fclose($server);
        EventLoop::getDriver()->stop();
    };
} elseif ($mode === 'amp') {
    $logger = new NullLogger();
    $limits = new ServerLimits(compression: false);
    $positive = static fn(int $value): int => max(1, $value); // as HttpServer does
    $server = SocketHttpServer::createForDirectAccess($logger, enableCompression: false, connectionLimit: $positive($limits->connections), connectionLimitPerIp: $positive($limits->connectionsPerIp), concurrencyLimit: $positive($limits->concurrentRequests), httpDriverFactory: new DefaultHttpDriverFactory($logger, streamTimeout: $limits->streamTimeout, connectionTimeout: $limits->connectionTimeout, headerSizeLimit: $positive($limits->headerBytes), bodySizeLimit: $limits->bodyBytes));
    $server->expose($listen, (new BindContext())->withTcpNoDelay());
    $start = static function () use ($server): string {
        $server->start(new ClosureRequestHandler(static function (AmpRequest $request): AmpResponse {
            $uri = $request->getUri();
            [$status, $body] = answer($uri->getPath(), $uri->getQuery());

            return new AmpResponse($status, ['content-type' => 'application/json'], $body);
        }), new DefaultErrorHandler());

        return (string) $server->getServers()[0]->getAddress();
    };
    $stop = static function () use ($server): void {
        $server->stop();
        EventLoop::getDriver()->stop();
    };
} elseif ($mode === 'raphp') {
    $server = new HttpServer(new NullLogger(), new ServerLimits(compression: false));
    foreach (['/hello', '/wait', '/cpu'] as $path) {
        $server->route('GET', $path, static function (Request $request) use ($path): Response {
            [$status, $body] = answer($path, $request->getUri()->getQuery());

            return new Response($status, ['content-type' => 'application/json'], $body);
        });
    }
    $supervisor = null;
    if ($dsn !== null) {
        $supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), new NullLogger()), new NullLogger());
        $supervisor->register(new WorkerDefinition('db', (new SelfCommand())->resolve(__DIR__ . '/db-worker.php'), pool: $dbWorkers, extraArguments: ["--dsn={$dsn}"]));
        $db = new Database($supervisor);
        $server->route('GET', '/db', static fn(): Response => new Response(200, ['content-type' => 'application/json'], json_encode($db->query(ITEMS, [random_int(0, 980)]), JSON_THROW_ON_ERROR)));
    }
    $server->expose($listen);
    $start = static function () use ($server, $supervisor): string {
        if ($supervisor !== null) {
            $supervisor->start();
            $supervisor->awaitReady('db');
        }
        $server->start();

        return $server->addresses()[0];
    };
    $stop = static function () use ($server, $supervisor): void {
        $server->stop();
        $supervisor?->stop();
        EventLoop::getDriver()->stop();
    };
} else {
    fwrite(STDERR, "--mode is raw, amp or raphp\n");

    exit(2);
}

if (PHP_OS_FAMILY === 'Windows') {
    // No signals on Windows: Ctrl+C and Ctrl+Break arrive through the console handler. The harness ends the process
    // outright (proc_terminate), which needs nothing here.
    sapi_windows_set_ctrl_handler(static function () use (&$stop): void {
        $stop();
    });
} else {
    foreach ([SIGTERM, SIGINT] as $signal) {
        EventLoop::unreference(EventLoop::onSignal($signal, static function () use (&$stop): void {
            $stop();
        }));
    }
}
EventLoop::queue(static function () use ($start): void {
    fwrite(STDOUT, 'READY ' . $start() . ' ' . getmypid() . "\n");
});
EventLoop::run();
