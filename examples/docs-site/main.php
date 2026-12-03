<?php

/**
 * docs-site: Raphp's documentation as a website, served by Raphp. The master serves HTTP; a worker reads the Markdown
 * files and renders them.
 *
 *   php examples/docs-site/main.php [--listen=127.0.0.1:8090] [--docs=DIR]
 *   php examples/docs-site/main.php --export=DIR [--docs=DIR]
 *   php examples/docs-site/main.php --self-check [--docs=DIR]
 *
 * --listen   the address to listen on (default 127.0.0.1:8090; port 0 picks a free one). Loopback by default:
 *            another address puts the site on that network, which is your decision to make.
 * --docs     the docs folder to show (default: the repository's docs/, or the copy packed with the program)
 * --export   write the whole site into DIR as static files and end (0 when every page was written)
 * --self-check  serve on a free loopback port, fetch every page, link and asset over HTTP, print the result as JSON
 *            and end: 0 when every check passed, 1 when one did not
 *
 * Prints `listening on http://ADDRESS` on stdout once it serves; logs go to stderr. Ctrl-C stops it in order:
 * requests in flight answered, then the worker. Exit code 130.
 *
 * The same file is also the worker: the supervisor starts it again with `--role=worker`.
 */

declare(strict_types=1);

use Raphp\Core\Kernel;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Examples\DocsSite\DocsService;
use Raphp\Examples\DocsSite\Exporter;
use Raphp\Examples\DocsSite\SelfCheck;
use Raphp\Examples\DocsSite\Site;
use Raphp\Filesystem\CooperativeFilesystem;
use Raphp\Http\HttpServer;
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

$listen = '127.0.0.1:8090';
$docs = null;
$export = null;
$selfCheck = false;
foreach (array_slice($argv ?? [], 1) as $argument) {
    if (str_starts_with($argument, '--listen=')) {
        $listen = substr($argument, 9);
    } elseif (str_starts_with($argument, '--docs=') && strlen($argument) > 7) {
        $docs = substr($argument, 7);
    } elseif (str_starts_with($argument, '--export=') && strlen($argument) > 9) {
        $export = substr($argument, 9);
    } elseif ($argument === '--self-check') {
        $selfCheck = true;
        $listen = '127.0.0.1:0';
    } else {
        fwrite(STDERR, "usage: main.php [--listen=HOST:PORT] [--docs=DIR] | --export=DIR [--docs=DIR] | --self-check [--docs=DIR]\n");

        exit(2);
    }
}
if ($docs !== null) {
    $real = realpath($docs);
    if ($real === false || !is_dir($real)) {
        fwrite(STDERR, "--docs: {$docs} is not a folder\n");

        exit(2);
    }
    $docs = $real;
}

$phar = Phar::running(false);
$logger = (new LoggerFactory())->create(LogLevel::Info, channel: 'master');

$supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), $logger), $logger);
$supervisor->register(new WorkerDefinition(
    DocsService::WORKER,
    (new SelfCommand())->resolve($phar !== '' ? $phar : __FILE__),
    restart: new RestartPolicy(initialDelay: 0.2),
    extraArguments: $docs === null ? [] : ["--docs={$docs}"],
));
$assets = Site::assets(__DIR__ . '/public'); // before the loop starts: no request reads a file in the master

$kernel = new Kernel($logger);
$kernel->onShutdown(static fn() => $supervisor->stop(), 'workers');

if ($export !== null) {
    exit($kernel->run(static function (Kernel $kernel) use ($supervisor, $assets, $export, $logger): void {
        $supervisor->start();
        $supervisor->awaitReady(DocsService::WORKER);
        $count = (new Exporter($supervisor, new CooperativeFilesystem(), $assets))->export($export);
        fwrite(STDOUT, "{$count} pages written to {$export}\n");
        $logger->info('export done', ['pages' => $count]);
    }));
}

$server = new HttpServer($logger);
(new Site($supervisor, $assets, $logger))->routes($server);
$server->expose($listen);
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
    $supervisor->awaitReady(DocsService::WORKER);
    $report = (new SelfCheck("http://{$address}"))->run();
    fwrite(STDOUT, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    $logger->info('self-check ' . ($report['passed'] ? 'passed' : 'FAILED'));
    $kernel->stop($report['passed'] ? 0 : Kernel::EXIT_ERROR);
}));
