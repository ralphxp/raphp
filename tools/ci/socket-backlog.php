<?php

declare(strict_types=1);

/**
 * How much a connected socket pair takes before a write waits when nobody reads (P10.13, Windows back-pressure).
 * Report only: prints, for each way of making the pair and each size of write, the bytes accepted without blocking.
 */

function pair(bool $fixedBuffers): array
{
    $pair = stream_socket_pair(PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) {
        throw new RuntimeException('no socket pair');
    }
    foreach ($pair as $stream) {
        stream_set_blocking($stream, false);
        if ($fixedBuffers && function_exists('socket_import_stream')) {
            $socket = socket_import_stream($stream);
            if ($socket !== false) {
                socket_set_option($socket, SOL_SOCKET, SO_SNDBUF, 65_536);
                socket_set_option($socket, SOL_SOCKET, SO_RCVBUF, 65_536);
            }
        }
    }

    return $pair;
}

function accepted(bool $fixedBuffers, int $writeSize): string
{
    [$a, $b] = pair($fixedBuffers);
    $chunk = str_repeat('x', $writeSize);
    $total = 0;
    $calls = 0;
    $started = hrtime(true);
    while ($total < 256 * 1024 * 1024 && (hrtime(true) - $started) < 5_000_000_000) {
        $n = @fwrite($a, $chunk);
        ++$calls;
        if ($n === false || $n === 0) {
            break;
        }
        $total += $n;
    }
    $sizes = '';
    if (function_exists('socket_import_stream') && ($socket = socket_import_stream($a)) !== false) {
        $sizes = sprintf(' (SO_SNDBUF %s)', var_export(socket_get_option($socket, SOL_SOCKET, SO_SNDBUF), true));
    }
    fclose($a);
    fclose($b);

    return sprintf('%-15s writes of %8d B: %10d B accepted in %d calls%s', $fixedBuffers ? 'fixed buffers,' : 'system buffers,', $writeSize, $total, $calls, $sizes);
}

echo PHP_OS_FAMILY, ' ', php_uname('r'), "\n";
foreach ([false, true] as $fixed) {
    foreach ([8192, 65_536, 1 << 20, 16 << 20] as $size) {
        echo accepted($fixed, $size), "\n";
    }
}
