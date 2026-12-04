<?php

declare(strict_types=1);

/**
 * Runs the Autobahn WebSocket test suite (crossbario/autobahn-testsuite, in a container) against Raphp's server and
 * client (plan P10.7), and summarises the reports. The core cases are 1 to 10; 12 and 13 test permessage-deflate,
 * which Raphp does not offer, and are left out.
 *
 *   php tools/autobahn/run.php [--side=server|client|both] [--out=DIR]
 *
 * Needs podman (or docker) and the image `crossbario/autobahn-testsuite`; the container uses the host's network.
 */

$options = getopt('', ['side:', 'out:']);
$side = (string) ($options['side'] ?? 'both');
$out = (string) ($options['out'] ?? sys_get_temp_dir() . '/raphp-autobahn');
$engine = trim((string) shell_exec('command -v podman || command -v docker'));
if ($engine === '') {
    fwrite(STDERR, "autobahn: neither podman nor docker is installed\n");

    exit(2);
}
@mkdir("{$out}/config", 0o777, true);
@mkdir("{$out}/reports", 0o777, true);
$image = 'docker.io/crossbario/autobahn-testsuite';
$exclude = ['12.*', '13.*'];
$failed = 0;

/** @return array<string, array<string, string>> agent => case => behavior, and its close behaviour when that is not OK */
function results(string $file): array
{
    $index = json_decode((string) @file_get_contents($file), true);
    $out = [];
    foreach (is_array($index) ? $index : [] as $agent => $cases) {
        foreach ((array) $cases as $case => $result) {
            $close = (string) ($result['behaviorClose'] ?? '?');
            $out[(string) $agent][(string) $case] = (string) ($result['behavior'] ?? '?') . (in_array($close, ['OK', 'INFORMATIONAL'], true) ? '' : ", close {$close}");
        }
    }

    return $out;
}

function summary(string $what, array $results): int
{
    $bad = 0;
    foreach ($results as $agent => $cases) {
        $counts = array_count_values($cases);
        ksort($counts);
        printf("%s (%s): %d cases: %s\n", $what, $agent, count($cases), json_encode($counts));
        foreach ($cases as $case => $behavior) {
            if (!in_array($behavior, ['OK', 'NON-STRICT', 'INFORMATIONAL'], true)) {
                printf("  case %s: %s\n", $case, $behavior);
                ++$bad;
            }
        }
    }

    return $bad;
}

if ($side === 'server' || $side === 'both') {
    $server = proc_open([PHP_BINARY, __DIR__ . '/echo-server.php', '--port=9002'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fgets($pipes[1]); // READY
    file_put_contents("{$out}/config/fuzzingclient.json", json_encode(['outdir' => '/reports/servers', 'servers' => [['agent' => 'raphp', 'url' => 'ws://127.0.0.1:9002']], 'cases' => ['*'], 'exclude-cases' => $exclude, 'exclude-agent-cases' => (object) []]));
    passthru(sprintf('%s run --rm --network host -v %s:/config:Z -v %s:/reports:Z %s wstest -m fuzzingclient -s /config/fuzzingclient.json > %s 2>&1', $engine, escapeshellarg("{$out}/config"), escapeshellarg("{$out}/reports"), $image, escapeshellarg("{$out}/fuzzingclient.log")));
    proc_terminate($server);
    proc_close($server);
    $failed += summary('server', results("{$out}/reports/servers/index.json"));
}
if ($side === 'client' || $side === 'both') {
    file_put_contents("{$out}/config/fuzzingserver.json", json_encode(['url' => 'ws://127.0.0.1:9001', 'outdir' => '/reports/clients', 'cases' => ['*'], 'exclude-cases' => $exclude, 'exclude-agent-cases' => (object) []]));
    $container = trim((string) shell_exec(sprintf('%s run -d --rm --network host -v %s:/config:Z -v %s:/reports:Z %s wstest -m fuzzingserver -s /config/fuzzingserver.json', $engine, escapeshellarg("{$out}/config"), escapeshellarg("{$out}/reports"), $image)));
    sleep(3);
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/client.php'));
    shell_exec(sprintf('%s stop %s', $engine, escapeshellarg($container)));
    $failed += summary('client', results("{$out}/reports/clients/index.json"));
}
printf("%s: reports in %s/reports\n", $failed === 0 ? 'every case passed' : "{$failed} cases failed", $out);
exit($failed === 0 ? 0 : 1);
