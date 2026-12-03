<?php

/**
 * A small web site on Raphp (plan P9.8): sign-up and login (passwords hashed in a worker), notes added through a
 * validated form with CSRF protection, a message kept in the session, links signed to expire, an API with bearer
 * tokens, and a trace id on every request and log line.
 *
 *   php examples/web-app/main.php                       http://127.0.0.1:8080
 *   php examples/web-app/main.php --listen=HOST:PORT    (port 0 picks a free one)
 *   php examples/web-app/main.php --self-check          use the site over loopback, print a JSON report, exit 0 or 1
 *
 * Signed links need a key: APP_KEY (32 bytes, base64url, as `Crypto::newKey()` gives), or one made at start, so
 * links stop working when the program restarts (as do the users and notes, which live in memory).
 */

declare(strict_types=1);

use Raphp\Auth\WorkerPasswordHasher;
use Raphp\Core\Kernel;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Crypto\Crypto;
use Raphp\Examples\WebApp\Notes;
use Raphp\Examples\WebApp\SelfCheck;
use Raphp\Examples\WebApp\Site;
use Raphp\Examples\WebApp\Users;
use Raphp\Http\HttpServer;
use Raphp\Http\ServerLimits;
use Raphp\Http\UrlSigner;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Supervisor\RestartPolicy;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;
use Raphp\Worker\WorkerArguments;

require __DIR__ . '/../../vendor/autoload.php';

// One program, two roles: the supervisor starts the worker as this same program with `--role=worker`.
if (WorkerArguments::isWorker($argv ?? [])) {
    require __DIR__ . '/worker.php'; // exits

    exit(1);
}

$listen = '127.0.0.1:8080';
$selfCheck = false;
foreach (array_slice($argv ?? [], 1) as $argument) {
    if (str_starts_with($argument, '--listen=')) {
        $listen = substr($argument, 9);
    } elseif ($argument === '--self-check') {
        [$selfCheck, $listen] = [true, '127.0.0.1:0'];
    } else {
        fwrite(STDERR, "usage: main.php [--listen=HOST:PORT] [--self-check]\n");

        exit(2);
    }
}

$logger = (new LoggerFactory())->create(LogLevel::Info, channel: 'master');
$key = getenv('APP_KEY');
try {
    $key = is_string($key) && $key !== '' ? sodium_base642bin($key, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING) : null;
} catch (SodiumException) {
    $key = '';
}
if ($key === null) {
    $key = Crypto::newKey();
    $logger->notice('no APP_KEY: a key was made for this run, so signed links stop working when it ends');
} elseif (strlen($key) !== Crypto::KEY_BYTES) {
    fwrite(STDERR, "APP_KEY is 32 bytes in base64url: make one with php -r 'echo sodium_bin2base64(random_bytes(32), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);'\n");

    exit(2);
}

$phar = Phar::running(false);
$supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), $logger), $logger);
$supervisor->register(new WorkerDefinition(
    'passwords',
    (new SelfCommand())->resolve($phar !== '' ? $phar : __FILE__),
    pool: 2,
    restart: new RestartPolicy(initialDelay: 0.2),
));

$server = new HttpServer($logger, new ServerLimits(bodyBytes: 64 * 1024));
$signer = new UrlSigner([$key]);
(new Site(new Users(), new Notes(), new WorkerPasswordHasher($supervisor, 'passwords'), $signer, $server->urls(signer: $signer), $logger))
    ->routes($server);
$server->expose($listen);

$kernel = new Kernel($logger);
$kernel->onShutdown(static fn() => $supervisor->stop(), 'workers');
$server->attach($kernel);

exit($kernel->run(static function (Kernel $kernel) use ($supervisor, $server, $selfCheck, $logger): void {
    $supervisor->start();
    $server->start();
    $address = $server->addresses()[0];
    fwrite(STDOUT, "listening on http://{$address}\n");
    if (!$selfCheck) {
        $kernel->awaitStop();

        return;
    }
    $supervisor->awaitReady('passwords');
    $report = (new SelfCheck("http://{$address}"))->run();
    fwrite(STDOUT, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    $logger->info('self-check ' . ($report['passed'] ? 'passed' : 'FAILED'));
    $kernel->stop($report['passed'] ? 0 : Kernel::EXIT_ERROR);
}));
