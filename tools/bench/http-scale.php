<?php

/**
 * Does throughput grow with the HTTP processes? (plan P10.5c) The same small app (`http-scale-app.php`) served by 1, 2
 * and 4 processes on one port, loaded by oha (50 keep-alive connections, 10 s after a 3 s warm-up); the CPU of all the
 * processes together, read from /proc (Linux). Then the cost of the relay (D96): a call to a compute worker made by the
 * master directly, against one made from an HTTP process through the master.
 *
 *   php tools/bench/http-scale.php [--processes=1,2,4] [--seconds=10] [--reuse-port=1|0]
 */

declare(strict_types=1);

use Psr\Log\NullLogger;
use Raphp\Http\HttpProcesses;
use Raphp\Network\SocketNetwork;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessRunner;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;
use Revolt\EventLoop;

require __DIR__ . '/../../vendor/autoload.php';

$options = getopt('', ['processes:', 'seconds:', 'reuse-port:']);
$option = static fn(string $name, string $default): string => is_string($options[$name] ?? null) ? $options[$name] : $default;
$counts = array_map('intval', explode(',', $option('processes', '1,2,4')));
$seconds = (int) $option('seconds', '10');
$reusePort = !isset($options['reuse-port']) || $options['reuse-port'] !== '0';
$oha = null;
foreach ([...explode(PATH_SEPARATOR, (string) getenv('PATH')), getenv('HOME') . '/.cargo/bin'] as $dir) {
    if ($dir !== '' && is_executable("{$dir}/oha")) {
        $oha = "{$dir}/oha";
    }
}
if ($oha === null) {
    fwrite(STDERR, "http-scale: oha is not installed (cargo install oha)\n");

    exit(2);
}

/** @param list<int> $pids */
function cpuTicks(array $pids): int
{
    $total = 0;
    foreach ($pids as $pid) {
        $stat = @file_get_contents("/proc/{$pid}/stat");
        if (is_string($stat)) {
            $fields = explode(' ', substr($stat, (int) strrpos($stat, ')') + 2));
            $total += (int) $fields[11] + (int) $fields[12];
        }
    }

    return $total;
}

EventLoop::queue(static function () use ($counts, $seconds, $reusePort, $oha): void {
    $spawner = new ProcessSpawner(new ChannelFactory(), new NullLogger());
    $workers = new Supervisor($spawner, new NullLogger());
    $workers->register(new WorkerDefinition('compute', (new SelfCommand())->resolve(__DIR__ . '/http-scale-worker.php')));
    $workers->start();
    $workers->awaitReady('compute');
    $runner = new ProcessRunner();
    $ticks = (int) shell_exec('getconf CLK_TCK');
    $ticks = $ticks > 0 ? $ticks : 100;
    printf("%d CPUs, PHP %s, sharing by %s; oha %d s, 50 connections\n\n%-10s %10s %12s %10s\n", (int) shell_exec('nproc'), PHP_VERSION, $reusePort ? 'SO_REUSEPORT' : 'an inherited listener', $seconds, 'processes', 'req/s', 'CPU µs/req', 'p99 ms');
    $relay = '';
    foreach ($counts as $count) {
        $processes = new HttpProcesses($spawner, new NullLogger(), (new SelfCommand())->resolve(__DIR__ . '/http-scale-app.php'), 'tcp://127.0.0.1:0', $count, $workers, $reusePort);
        $processes->start();
        $url = 'http://' . $processes->address() . '/hello';
        $runner->run([$oha, '-z', '3s', '-c', '50', '--no-tui', $url], timeout: 30.0);
        $before = cpuTicks($processes->pids());
        $result = $runner->run([$oha, '-z', "{$seconds}s", '-c', '50', '--no-tui', '--output-format', 'json', $url], timeout: $seconds + 30.0);
        $used = cpuTicks($processes->pids()) - $before;
        $json = json_decode($result->stdout, true);
        $summary = is_array($json) && is_array($json['summary'] ?? null) ? $json['summary'] : [];
        $percentiles = is_array($json) && is_array($json['latencyPercentiles'] ?? null) ? $json['latencyPercentiles'] : [];
        $rps = is_numeric($summary['requestsPerSec'] ?? null) ? (float) $summary['requestsPerSec'] : 0.0;
        $p99 = is_numeric($percentiles['p99'] ?? null) ? (float) $percentiles['p99'] * 1000 : 0.0;
        printf("%-10d %10.0f %12.1f %10.2f\n", $count, $rps, $rps > 0 ? $used / $ticks * 1e6 / ($rps * $seconds) : 0, $p99);
        if ($relay === '') {
            // without blocking: the master's loop relays the calls this request makes
            $socket = (new SocketNetwork())->connect('tcp://' . $processes->address());
            $socket->write("GET /relay?n=2000 HTTP/1.1\r\nHost: a\r\nConnection: close\r\n\r\n");
            $answer = '';
            while (($chunk = $socket->read()) !== null) {
                $answer .= $chunk;
            }
            $relay = substr($answer, (int) strpos($answer, "\r\n\r\n") + 4);
        }
        $processes->stop();
    }
    $started = hrtime(true);
    for ($i = 0; $i < 2000; $i++) {
        $workers->call('compute', 'echo', ['value' => $i]);
    }
    printf("\na call to the compute pool, one at a time: from the master %.1f µs; from an HTTP process, relayed by the master, %s µs\n", (hrtime(true) - $started) / 1e3 / 2000, $relay);
    $workers->stop(1.0);
});
EventLoop::run();
