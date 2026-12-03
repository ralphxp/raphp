<?php

/**
 * hello-gui: the file scanner of FRAMEWORK 8.2, a window driven from PHP with the work done by a worker process.
 *
 *   make shim && php examples/hello-gui/main.php [--path=DIR] [--slow] [--library=PATH] [--headless]
 *
 * --path      the folder to start with (default: your home folder)
 * --slow      pace the scan (a pause every 200 entries), so that there is time to cancel or crash it
 * --library   the shim to load (default: packed, the one it carries; otherwise the release build, then the debug one)
 * --headless  no window (for tests); the screen still runs
 * --scan-once scan --path once through the screen, as the Scan button does, print the result as JSON and end:
 *             0 when the scan finished, 1 when it did not (for a clean-container test, P6.7)
 *
 * The same file is also the worker: the supervisor starts it again with `--role=worker` (one entry for a phar or a
 * standalone binary, P6.2). Packed as a phar (`bash build/phar/build.sh`), the shim is looked for next to the phar.
 *
 * Try: Scan; Cancel during a scan; "Crash the worker" during a scan (the window stays, the worker comes back).
 * Closing the window ends the application: the window goes first, then the worker is stopped in order.
 */

declare(strict_types=1);

use Psr\Log\LoggerInterface;
use Raphp\Core\Kernel;
use Raphp\Core\Logging\LoggerFactory;
use Raphp\Core\Logging\LogLevel;
use Raphp\Examples\HelloGui\FilesScreen;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Supervisor\RestartPolicy;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;
use Raphp\Ui\Application;
use Raphp\Ui\Ffi\Loader;
use Raphp\Ui\Ffi\ShimLocator;
use Raphp\Ui\Window;
use Raphp\Ui\WorkerClient;
use Raphp\Worker\WorkerArguments;

require __DIR__ . '/../../vendor/autoload.php';

// One program, two roles (P6.2, P6.4): the supervisor starts workers as this same program with `--role=worker`.
if (WorkerArguments::isWorker($argv ?? [])) {
    require __DIR__ . '/worker.php'; // exits

    exit(1);
}

$root = dirname(__DIR__, 2);
// Packed (a phar, or a standalone binary), this file is inside it; the program to start again is the package, and the
// shim it carries is loaded from memory (P6.5).
$phar = Phar::running(false);
$self = $phar !== '' ? $phar : __FILE__;
$library = match (true) {
    $phar !== '' => null, // packed: the shim it carries, from memory (or next to it): ShimLocator
    is_file("{$root}/shim/target/release/libraphp.so") => "{$root}/shim/target/release/libraphp.so",
    default => "{$root}/shim/target/debug/libraphp.so",
};
$home = getenv('HOME');
$path = is_string($home) && $home !== '' ? $home : '/';
$pace = 0;
$headless = false;
$scanOnce = false;
foreach (array_slice($argv ?? [], 1) as $argument) {
    if (str_starts_with($argument, '--path=')) {
        $path = substr($argument, 7);
    } elseif (str_starts_with($argument, '--library=')) {
        $library = substr($argument, 10);
    } elseif ($argument === '--slow') {
        $pace = 20;
    } elseif ($argument === '--headless') {
        $headless = true;
    } elseif ($argument === '--scan-once') {
        $scanOnce = true;
    } else {
        fwrite(STDERR, "usage: main.php [--path=DIR] [--slow] [--library=PATH] [--headless] [--scan-once]\n");

        exit(2);
    }
}

/** @var LoggerInterface $logger */
$logger = (new LoggerFactory())->create(LogLevel::Info, channel: 'master');

$supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), $logger), $logger);
$supervisor->register(new WorkerDefinition(
    'files',
    (new SelfCommand())->resolve($self),
    restart: new RestartPolicy(initialDelay: 0.2),
));

$header = "{$root}/shim/include/raphp.h";
if ($library === null) {
    $locator = new ShimLocator(new Loader($logger), $logger);
    $loaded = $locator->load($root, dirname($phar), $header);
    $logger->info('the shim is loaded', ['from' => $locator->source()]);
} else {
    $loaded = (new Loader($logger))->load($library, $header);
}
$shim = $loaded->start($headless ? [] : ['backend' => 'window']);
$app = new Application(new Kernel($logger), $shim, $logger, $supervisor);
$screen = new FilesScreen(new WorkerClient($supervisor, 'files'), $app->currentTheme(), $path, $pace);
$window = $app->open($screen, new Window(title: 'hello-gui: scan a folder', width: 560, height: 320));

if (!$scanOnce) {
    exit($app->run());
}

exit($app->run(static function (Application $app) use ($supervisor, $screen, $window, $path): void {
    $supervisor->awaitReady('files');
    $state = $app->state($window);
    if ($state === null) {
        $app->quit(1);

        return;
    }
    /** @var Raphp\Ui\Screen\ScreenState<Raphp\Examples\HelloGui\FilesState> $state */
    $screen->scan($state, $path);
    $done = $state->get();
    fwrite(STDOUT, json_encode(['path' => $path, 'files' => $done->files, 'folders' => $done->folders, 'bytes' => $done->bytes, 'status' => $done->status, 'failed' => $done->failed], JSON_UNESCAPED_SLASHES) . "\n");
    $app->quit($done->failed || !str_starts_with($done->status, 'Done') ? 1 : 0);
}));
