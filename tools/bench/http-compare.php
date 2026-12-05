<?php

/**
 * The HTTP benchmark of plan P10.1: the servers of `http-target.php` (raw, amp, raphp) and nginx + PHP-FPM, side by
 * side, under the same load from oha. With the endpoint `db`, the read-only benchmark of plan P11.3 too.
 *
 *   php tools/bench/http-compare.php [--servers=raw,amp,raphp,fpm1,fpm4] [--endpoints=hello,wait,cpu]
 *                                    [--seconds=10] [--runs=3] [--warmup=5] [--connections=50] [--idle=1000]
 *                                    [--db-workers=4] [--json=FILE]
 *
 * --servers      which to measure: raw, amp, raphp (one PHP process each), fpm1 and fpm4 (nginx, one worker process,
 *                in front of PHP-FPM with 1 or 4 PHP processes)
 * --endpoints    hello (17 bytes), wait (an answer after 50 ms), cpu (2,000 chained SHA-256 hashes); also missing
 *                (a 404, not in the default list: it checks that only answers of 200 are counted), and db (P11.3: 20
 *                rows of a 1,000-row table in PostgreSQL from a random place, as JSON; raphp, fpm1 and fpm4 only). For
 *                db, a private PostgreSQL is started in a temporary folder (initdb and postgres on the PATH, or in
 *                /usr/lib/postgresql/<version>/bin), reached by a Unix socket, durability off; its own CPU is not
 *                counted for any server
 * --db-workers   raphp's database workers for db (their CPU and memory are counted with the server's); PHP-FPM
 *                connects from each of its PHP processes, with a persistent PDO connection (its best case)
 * --seconds      how long each measurement runs
 * --runs         measurements per server and endpoint; the median is reported, with the spread (max-min)/median
 * --warmup       seconds of load before the first measurement (the first seconds run measurably slower)
 * --connections  connections kept open by oha (keep-alive)
 * --idle         idle connections opened to measure memory per connection (0 to skip; not for fpm)
 *
 * For each server and endpoint: requests/s, p50, p99, the CPU the server's PHP processes used per request, and their
 * resident memory. Needs `oha` (cargo install oha) and, for fpm, `nginx` and `php-fpm` on the PATH. Runs on Linux, macOS
 * and Windows (no fpm there); only Linux is measured so far.
 */

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

const TARGET = __DIR__ . '/http-target.php';
const PATHS = ['hello' => '/hello', 'wait' => '/wait?ms=50', 'cpu' => '/cpu?n=2000', 'missing' => '/missing', 'db' => '/db'];
const ITEMS = 'SELECT id, name, price FROM items WHERE id > ? ORDER BY id LIMIT 20'; // as http-target.php's

$servers = ['raw', 'amp', 'raphp', 'fpm1', 'fpm4'];
$endpoints = ['hello', 'wait', 'cpu'];
$seconds = 10;
$runs = 3;
$warmup = 5;
$connections = 50;
$idle = 1000;
$jsonFile = null;
$dbWorkers = 4;
foreach (array_slice($argv ?? [], 1) as $argument) {
    [$name, $value] = array_pad(explode('=', $argument, 2), 2, '');
    match ($name) {
        '--servers' => $servers = explode(',', $value),
        '--endpoints' => $endpoints = explode(',', $value),
        '--seconds' => $seconds = max(1, (int) $value),
        '--runs' => $runs = max(1, (int) $value),
        '--warmup' => $warmup = max(0, (int) $value),
        '--connections' => $connections = max(1, (int) $value),
        '--idle' => $idle = max(0, (int) $value),
        '--json' => $jsonFile = $value,
        '--db-workers' => $dbWorkers = max(1, (int) $value),
        default => usage("unknown argument {$argument}"),
    };
}
foreach ($servers as $server) {
    in_array($server, ['raw', 'amp', 'raphp', 'fpm1', 'fpm4'], true) || usage("unknown server {$server}");
    if (PHP_OS_FAMILY === 'Windows' && str_starts_with($server, 'fpm')) {
        usage('PHP-FPM does not run on Windows: leave fpm1 and fpm4 out of --servers');
    }
}
foreach ($endpoints as $endpoint) {
    isset(PATHS[$endpoint]) || usage("unknown endpoint {$endpoint}");
}
$oha = findProgram('oha', [getenv('HOME') . '/.cargo/bin/oha']) ?? usage('oha is not installed (cargo install oha)');

function usage(string $message): never
{
    fwrite(STDERR, "http-compare: {$message}\n");

    exit(2);
}

/** @param list<string> $extra programs' full paths to try after the PATH */
function findProgram(string $name, array $extra = []): ?string
{
    $suffixes = PHP_OS_FAMILY === 'Windows' ? ['.exe', ''] : [''];
    foreach ([...explode(PATH_SEPARATOR, (string) getenv('PATH')), ...array_map(static fn(string $path): string => dirname($path), $extra)] as $dir) {
        foreach ($suffixes as $suffix) {
            if ($dir !== '' && is_file("{$dir}/{$name}{$suffix}") && is_executable("{$dir}/{$name}{$suffix}")) {
                return "{$dir}/{$name}{$suffix}";
            }
        }
    }

    return null;
}

/**
 * @param list<string> $command
 *
 * @return array{0: resource, 1: array<int, resource>}
 */
function spawn(array $command, ?string $cwd = null): array
{
    $process = proc_open($command, [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if ($process === false) {
        fwrite(STDERR, 'cannot start ' . ($command[0] ?? '?') . "\n");

        exit(1);
    }

    return [$process, $pipes];
}

/** @param resource $process */
function stopProcess($process): void
{
    if (!function_exists('posix_kill')) {
        proc_terminate($process); // Windows: no signals; TerminateProcess
        proc_close($process);

        return;
    }
    $pid = proc_get_status($process)['pid'];
    posix_kill($pid, SIGTERM);
    for ($i = 0; $i < 50 && proc_get_status($process)['running']; ++$i) {
        usleep(100_000);
    }
    if (proc_get_status($process)['running']) {
        posix_kill($pid, SIGKILL);
    }
    proc_close($process);
}

/**
 * CPU seconds (user + system) and resident memory in KiB of a process, read the way its system offers: /proc on Linux,
 * ps on macOS and the BSDs, PowerShell on Windows. Zero for a process that is gone.
 *
 * @return array{float, int}
 */
function usageOf(int $pid): array
{
    if (PHP_OS_FAMILY === 'Linux') {
        $stat = @file_get_contents("/proc/{$pid}/stat");
        $status = @file_get_contents("/proc/{$pid}/status");
        if ($stat === false || $status === false) {
            return [0.0, 0];
        }
        $fields = explode(' ', substr($stat, (int) strrpos($stat, ')') + 2));

        return [
            ((int) $fields[11] + (int) $fields[12]) / 100, // utime, stime in clock ticks (100 per second on Linux)
            preg_match('/^VmRSS:\s+(\d+) kB/m', $status, $m) === 1 ? (int) $m[1] : 0,
        ];
    }
    if (PHP_OS_FAMILY === 'Windows') {
        $out = (string) shell_exec('powershell -NoProfile -Command "$p = Get-Process -Id ' . $pid . ' -ErrorAction SilentlyContinue; if ($p) { \"$($p.TotalProcessorTime.TotalSeconds) $($p.WorkingSet64)\" }"');
        $parts = explode(' ', trim($out));

        return count($parts) === 2 ? [(float) $parts[0], intdiv((int) $parts[1], 1024)] : [0.0, 0];
    }
    $out = trim((string) shell_exec('ps -o time=,rss= -p ' . $pid . ' 2>/dev/null'));
    if (preg_match('/^(?:(\d+)-)?(?:(\d+):)?(\d+):(\d+(?:\.\d+)?)\s+(\d+)$/', $out, $m) !== 1) {
        return [0.0, 0];
    }

    return [86400 * (int) $m[1] + 3600 * (int) $m[2] + 60 * (int) $m[3] + (float) $m[4], (int) $m[5]];
}

function cpuOf(int $pid): float
{
    return usageOf($pid)[0];
}

function rssKib(int $pid): int
{
    return usageOf($pid)[1];
}

function isRunning(int $pid): bool
{
    return PHP_OS_FAMILY === 'Linux' ? file_exists("/proc/{$pid}") : usageOf($pid) !== [0.0, 0];
}

/** @return list<int> the process and its children (one level: PHP-FPM's master and its workers) */
function withChildren(int $pid): array
{
    if (PHP_OS_FAMILY !== 'Linux') {
        $children = [];
        foreach (explode("\n", trim((string) shell_exec('pgrep -P ' . $pid))) as $line) {
            if (ctype_digit($line)) {
                $children[] = (int) $line;
            }
        }

        return [$pid, ...$children];
    }
    $pids = [$pid];
    $files = glob('/proc/[0-9]*/stat');
    foreach ($files === false ? [] : $files as $file) {
        $stat = @file_get_contents($file);
        if ($stat !== false && (int) explode(' ', substr($stat, (int) strrpos($stat, ')') + 2))[1] === $pid) {
            $pids[] = (int) basename(dirname($file));
        }
    }

    return $pids;
}

/**
 * Runs oha and returns what is used of its JSON summary: answers by status, the run's length, p50 and p99 in seconds.
 *
 * @return array{statuses: array<int, int>, total: float, p50: float, p99: float}
 */
function load(string $oha, string $url, int $seconds, int $connections): array
{
    [$process, $pipes] = spawn([$oha, '-z', "{$seconds}s", '-c', (string) $connections, '--no-tui', '--output-format', 'json', $url]);
    $out = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($process);
    $result = json_decode($out, true);
    $result = is_array($result) ? $result : [];
    $number = static fn(mixed $value): float => is_int($value) || is_float($value) ? (float) $value : 0.0;
    $statuses = [];
    foreach (is_array($result['statusCodeDistribution'] ?? null) ? $result['statusCodeDistribution'] : [] as $status => $count) {
        $statuses[(int) $status] = is_int($count) ? $count : 0;
    }
    $summary = is_array($result['summary'] ?? null) ? $result['summary'] : [];
    $percentiles = is_array($result['latencyPercentiles'] ?? null) ? $result['latencyPercentiles'] : [];

    return [
        'statuses' => $statuses,
        'total' => $number($summary['total'] ?? $seconds),
        'p50' => $number($percentiles['p50'] ?? 0),
        'p99' => $number($percentiles['p99'] ?? 0),
    ];
}

/**
 * Opens $count idle keep-alive connections and returns the server's resident memory growth per connection, in KiB.
 *
 * @param list<int> $pids
 */
function idleCost(string $address, int $count, array $pids): ?float
{
    if ($count === 0) {
        return null;
    }
    $before = array_sum(array_map(rssKib(...), $pids));
    $sockets = [];
    for ($i = 0; $i < $count; ++$i) {
        $socket = @stream_socket_client("tcp://{$address}", $errno, $errstr, 2);
        if ($socket === false) {
            break;
        }
        fwrite($socket, "GET /hello HTTP/1.1\r\nHost: x\r\n\r\n");
        $sockets[] = $socket;
    }
    foreach ($sockets as $socket) {
        fread($socket, 4096);   // each has been answered, and now waits idle
    }
    usleep(500_000);
    $after = array_sum(array_map(rssKib(...), $pids));
    foreach ($sockets as $socket) {
        fclose($socket);
    }

    return $sockets === [] ? null : ($after - $before) / count($sockets);
}

/**
 * One measurement: oha for $seconds, the CPU the server's processes used meanwhile, and a check that none died.
 *
 * @param list<int> $pids
 *
 * @return array{requests_per_second: float, ok: int, other_status: int, p50_ms: float, p99_ms: float, cpu_us_per_request: ?float}
 */
function measure(string $oha, string $url, int $seconds, int $connections, array $pids, string $what): array
{
    $cpuBefore = array_sum(array_map(cpuOf(...), $pids));
    $summary = load($oha, $url, $seconds, $connections);
    $cpuAfter = array_sum(array_map(cpuOf(...), $pids));
    foreach ($pids as $pid) {
        if (!isRunning($pid)) {
            fwrite(STDERR, "{$what}: the server died; the results are not valid\n");

            exit(1);
        }
    }
    $ok = $summary['statuses'][200] ?? 0;

    return [
        'requests_per_second' => round($ok / max(0.001, $summary['total']), 1), // successful answers only
        'ok' => $ok,
        'other_status' => array_sum($summary['statuses']) - $ok,
        'p50_ms' => round(1000 * $summary['p50'], 2),
        'p99_ms' => round(1000 * $summary['p99'], 2),
        'cpu_us_per_request' => $ok > 0 ? round(1e6 * ($cpuAfter - $cpuBefore) / $ok, 1) : null,
    ];
}

/**
 * A private PostgreSQL for the endpoint db, with the table `items` (1,000 rows); stopped when this script ends.
 */
function startDatabase(): string
{
    try {
        $database = \Raphp\Tests\Support\PostgresServer::start();
    } catch (Throwable $e) {
        usage('the db endpoint needs PostgreSQL (initdb, postgres) and pdo_pgsql: ' . $e->getMessage());
    }
    register_shutdown_function(static fn() => $database->stop());
    $pdo = $database->pdo();
    $pdo->exec('CREATE TABLE items (id int PRIMARY KEY, name text NOT NULL, price numeric(8,2) NOT NULL)');
    $pdo->exec("INSERT INTO items SELECT i, 'item ' || i, (i * 37 % 10000) / 100.0 FROM generate_series(1, 1000) AS i");
    $pdo->exec('VACUUM ANALYZE items');

    return $database->dsn();
}

/**
 * Starts a server.
 *
 * @return array{stop: Closure(): void, address: string, php: list<int>}
 */
function startServer(string $server, ?string $dsn = null, int $dbWorkers = 4): array
{
    if (!str_starts_with($server, 'fpm')) {
        [$process, $pipes] = spawn([PHP_BINARY, TARGET, '--mode=' . $server, ...($dsn !== null && $server === 'raphp' ? ["--dsn={$dsn}", "--db-workers={$dbWorkers}"] : [])]);
        $line = '';
        $read = [$pipes[1]];
        $w = $e = null;
        if (stream_select($read, $w, $e, 10) === 1) {
            $line = (string) fgets($pipes[1]);
        }
        if (preg_match('/^READY (\S+) (\d+)/', $line, $m) !== 1) {
            fwrite(STDERR, "{$server} did not start: " . $line . stream_get_contents($pipes[2]) . "\n");

            exit(1);
        }

        return ['stop' => static fn() => stopProcess($process), 'address' => $m[1], 'php' => withChildren((int) $m[2])]; // with its database workers
    }

    $children = $server === 'fpm4' ? 4 : 1;
    $dir = sys_get_temp_dir() . '/raphp-fpm-' . bin2hex(random_bytes(4));
    mkdir("{$dir}/www", 0o700, true);
    mkdir("{$dir}/tmp", 0o700);
    $answer = "header('content-type: application/json');\n";
    file_put_contents("{$dir}/www/hello.php", "<?php\n{$answer}\$b = '{\"hello\":\"world\"}'; header('content-length: ' . strlen(\$b)); echo \$b;\n");
    file_put_contents("{$dir}/www/wait.php", "<?php\n{$answer}usleep(max(0, min(10000, (int) (\$_GET['ms'] ?? 50))) * 1000); \$b = '{\"hello\":\"world\"}'; header('content-length: ' . strlen(\$b)); echo \$b;\n");
    file_put_contents("{$dir}/www/cpu.php", "<?php\n{$answer}\$h = str_repeat(\"\\0\", 64); for (\$i = 0, \$n = max(1, min(1000000, (int) (\$_GET['n'] ?? 2000))); \$i < \$n; ++\$i) { \$h = hash('sha256', \$h); } header('content-length: ' . strlen(\$h)); echo \$h;\n");
    $db = $dsn === null ? '' : var_export($dsn, true);
    file_put_contents("{$dir}/www/db.php", "<?php\n{$answer}\$pdo = new PDO({$db}, null, null, [PDO::ATTR_PERSISTENT => true, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]); \$s = \$pdo->prepare(" . var_export(ITEMS, true) . "); \$s->execute([random_int(0, 980)]); \$b = json_encode(\$s->fetchAll(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR); header('content-length: ' . strlen(\$b)); echo \$b;\n");
    file_put_contents("{$dir}/fpm.conf", "[global]\npid = {$dir}/fpm.pid\nerror_log = {$dir}/fpm.log\ndaemonize = no\n[www]\nlisten = {$dir}/fpm.sock\npm = static\npm.max_children = {$children}\n");
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if ($socket === false) {
        usage('cannot find a free port');
    }
    $address = (string) stream_socket_get_name($socket, false);
    fclose($socket);
    file_put_contents("{$dir}/nginx.conf", "worker_processes 1;\npid {$dir}/nginx.pid;\nerror_log {$dir}/nginx.log;\nevents { worker_connections 4096; }\nhttp {\n access_log off;\n client_body_temp_path {$dir}/tmp; proxy_temp_path {$dir}/tmp; fastcgi_temp_path {$dir}/tmp; uwsgi_temp_path {$dir}/tmp; scgi_temp_path {$dir}/tmp;\n server {\n  listen {$address};\n  location ~ ^/(hello|wait|cpu|db)\$ { include /etc/nginx/fastcgi_params; fastcgi_param SCRIPT_FILENAME {$dir}/www/\$1.php; fastcgi_pass unix:{$dir}/fpm.sock; }\n }\n}\n");
    [$fpm] = spawn([findProgram('php-fpm', ['/usr/sbin/php-fpm']) ?? usage('php-fpm is not installed'), '-F', '-y', "{$dir}/fpm.conf"]);
    for ($i = 0; $i < 100 && !file_exists("{$dir}/fpm.sock"); ++$i) {
        usleep(50_000);
    }
    [$nginx] = spawn([findProgram('nginx', ['/usr/sbin/nginx']) ?? usage('nginx is not installed'), '-p', $dir, '-c', "{$dir}/nginx.conf", '-g', 'daemon off;']);
    usleep(500_000);
    $fpmPid = proc_get_status($fpm)['pid'];

    return [
        'stop' => static function () use ($nginx, $fpm, $dir): void {
            stopProcess($nginx);
            stopProcess($fpm);
            exec('rm -rf ' . escapeshellarg($dir));
        },
        'address' => $address,
        'php' => withChildren($fpmPid),
    ];
}

function cpuCount(): int
{
    $count = match (PHP_OS_FAMILY) {
        'Windows' => (int) getenv('NUMBER_OF_PROCESSORS'),
        'Linux' => (int) shell_exec('nproc'),
        default => (int) shell_exec('sysctl -n hw.ncpu'),
    };

    return max(1, $count);
}

$results = [];
$machine = ['os' => PHP_OS_FAMILY . ' ' . php_uname('m'), 'cpus' => cpuCount(), 'php' => PHP_VERSION, 'opcache' => (bool) ini_get('opcache.enable_cli'), 'jit' => (string) ini_get('opcache.jit'), 'uv' => extension_loaded('uv'), 'oha' => trim((string) shell_exec(escapeshellarg($oha) . ' --version'))];
fwrite(STDOUT, sprintf("%s, %d CPUs, PHP %s, OPcache %s, JIT %s, ext-uv %s, %s; %d warm-up s, %d runs of %d s, %d connections; median run\n\n", $machine['os'], $machine['cpus'], $machine['php'], $machine['opcache'] ? 'on' : 'off', ($machine['jit'] === '' ? 'off' : $machine['jit']), $machine['uv'] ? 'yes' : 'no', $machine['oha'], $warmup, $runs, $seconds, $connections));
fwrite(STDOUT, sprintf("%-7s %-6s %10s %7s %9s %9s %12s %10s %11s\n", 'server', 'path', 'req/s', 'spread', 'p50 ms', 'p99 ms', 'CPU µs/req', 'RSS MiB', 'KiB/idle'));

$dsn = in_array('db', $endpoints, true) ? startDatabase() : null;
foreach ($servers as $server) {
    $started = startServer($server, $dsn, $dbWorkers);
    $base = 'http://' . $started['address'];
    $idleKib = str_starts_with($server, 'fpm') ? null : idleCost($started['address'], $idle, $started['php']);
    foreach ($endpoints as $endpoint) {
        if ($endpoint === 'db' && in_array($server, ['raw', 'amp'], true)) {
            continue; // the bare layers have no database
        }
        $url = $base . PATHS[$endpoint];
        if ($warmup > 0) {
            load($oha, $url, $warmup, $connections);
        }
        $measured = [];
        for ($run = 0; $run < $runs; ++$run) {
            $measured[] = measure($oha, $url, $seconds, $connections, $started['php'], "{$server} {$endpoint}");
        }
        usort($measured, static fn(array $a, array $b): int => $a['requests_per_second'] <=> $b['requests_per_second']);
        $rates = array_column($measured, 'requests_per_second');
        if ($rates === []) {
            continue; // not reached: --runs is at least 1
        }
        $median = $measured[intdiv(count($measured), 2)];
        $row = ['server' => $server, 'endpoint' => $endpoint] + $median + [
            'runs' => $rates,
            'spread' => $median['requests_per_second'] > 0 ? round((max($rates) - min($rates)) / $median['requests_per_second'], 3) : null,
            'rss_mib' => round(array_sum(array_map('rssKib', $started['php'])) / 1024, 1),
            'kib_per_idle_connection' => $idleKib === null ? null : round($idleKib, 1),
        ];
        $results[] = $row;
        fwrite(STDOUT, sprintf("%-7s %-6s %10.0f %6.0f%% %9.2f %9.2f %12s %10.1f %11s\n", $server, $endpoint, $row['requests_per_second'], 100 * ($row['spread'] ?? 0), $row['p50_ms'], $row['p99_ms'], $row['cpu_us_per_request'] ?? '-', $row['rss_mib'], $row['kib_per_idle_connection'] ?? '-'));
    }
    ($started['stop'])();
}

if ($jsonFile !== null) {
    file_put_contents($jsonFile, json_encode(['machine' => $machine, 'seconds' => $seconds, 'runs' => $runs, 'warmup' => $warmup, 'connections' => $connections, 'results' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
}
