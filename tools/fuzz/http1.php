<?php

/**
 * Fuzzes Raphp's HTTP/1.1 request parser (plan P10.4b): requests built from valid parts are mutated (bytes flipped,
 * inserted, deleted, parts repeated or swapped) and fed in random pieces. The parser must never throw, must stop
 * (no endless loop), and must give the same result however the bytes are cut.
 *
 *   php tools/fuzz/http1.php [--runs=100000] [--seed=N]
 *
 * Exits 1 on the first failure, printing the input that caused it (as JSON) so a test can be made of it.
 */

declare(strict_types=1);

use Raphp\Http\Server\Http1\ParseError;
use Raphp\Http\Server\Http1\Parser;
use Raphp\Http\Server\Http1\RequestHead;

require __DIR__ . '/../../vendor/autoload.php';

/**
 * @param list<string> $pieces
 *
 * @return list<string> one result line per event, the body pieces joined per request
 */
function parseAll(array $pieces): array
{
    $parser = new Parser(headerBytes: 2048, headerCount: 20);
    $out = [];
    $body = '';
    foreach ($pieces as $piece) {
        $events = $parser->feed($piece);
        $guard = 0;
        for (; $guard < 10_000; $guard++) {
            foreach ($events as $event) {
                if ($event instanceof RequestHead) {
                    $out[] = "head {$event->method} {$event->target} {$event->version} " . json_encode($event->headers) . ' ' . var_export($event->chunked, true) . ' ' . var_export($event->contentLength, true);
                } elseif (is_string($event)) {
                    $body .= $event;
                } elseif ($event === true) {
                    $out[] = 'body ' . md5($body);
                    $body = '';
                    $out[] = 'end';
                } elseif ($event instanceof ParseError) {
                    $out[] = "error {$event->status}";
                }
            }
            if ($events === [] || end($events) !== true) {
                break;
            }
            $events = $parser->next();
        }
        if ($guard === 10_000) {
            throw new RuntimeException('the parser did not stop');
        }
    }

    return $out;
}

function mutate(string $wire): string
{
    $mutations = mt_rand(1, 4);
    for ($i = 0; $i < $mutations; $i++) {
        $at = mt_rand(0, max(0, strlen($wire) - 1));
        $wire = match (mt_rand(0, 6)) {
            0 => substr_replace($wire, chr(mt_rand(0, 255)), $at, 1),
            1 => substr_replace($wire, ["\r", "\n", "\r\n", ' ', "\t", ':', ';', '0', 'F', "\0", ','][mt_rand(0, 10)], $at, 0),
            2 => substr_replace($wire, '', $at, mt_rand(1, 4)),
            3 => substr_replace($wire, substr($wire, $at, mt_rand(1, 20)), $at, 0),
            4 => substr_replace($wire, ['Content-Length: 3', 'Transfer-Encoding: chunked', 'Content-Length: -1', "\r\n\r\n", '0\r\n\r\n', 'HTTP/1.0', 'HTTP/2.0'][mt_rand(0, 6)] . "\r\n", $at, 0),
            5 => strtoupper($wire),
            default => $wire . $wire,
        };
    }

    return $wire;
}

/** @return list<string> */
function cut(string $wire): array
{
    $pieces = [];
    for ($at = 0; $at < strlen($wire);) {
        $length = mt_rand(1, 40);
        $pieces[] = substr($wire, $at, $length);
        $at += $length;
    }

    return $pieces;
}

$options = getopt('', ['runs:', 'seed:']);
$runs = (int) ($options['runs'] ?? 100_000);
$seed = (int) ($options['seed'] ?? random_int(1, PHP_INT_MAX));
mt_srand($seed);
$seeds = [
    "GET / HTTP/1.1\r\nHost: a\r\n\r\n",
    "POST /form HTTP/1.1\r\nContent-Length: 5\r\nX-A: b\r\n\r\nhello",
    "POST /up HTTP/1.1\r\nTransfer-Encoding: chunked\r\n\r\n3;x=1\r\nabc\r\n1\r\nd\r\n0\r\n\r\n",
    "GET /a HTTP/1.0\r\n\r\nGET /b HTTP/1.1\r\nConnection: close\r\n\r\n",
    "\r\n\r\nOPTIONS * HTTP/1.1\r\nHost: a\r\n\r\n",
];
$outcomes = [];
$started = hrtime(true);
for ($run = 1; $run <= $runs; $run++) {
    $wire = mutate($seeds[mt_rand(0, count($seeds) - 1)]);
    try {
        $whole = parseAll([$wire]);
        $cut = parseAll(cut($wire));
        if ($whole !== $cut) {
            throw new RuntimeException('cutting the bytes changed the result: ' . json_encode([$whole, $cut]));
        }
    } catch (Throwable $failure) {
        fwrite(STDERR, "run {$run} (seed {$seed}) failed: " . get_class($failure) . ': ' . $failure->getMessage() . "\ninput: " . json_encode($wire) . "\n");
        exit(1);
    }
    $last = end($whole);
    $kind = is_string($last) ? explode(' ', $last)[0] . (str_starts_with($last, 'error') ? ' ' . substr($last, 6) : '') : 'none';
    $outcomes[$kind] = ($outcomes[$kind] ?? 0) + 1;
}
ksort($outcomes);
printf("%d inputs, seed %d, %.1f s: no failure. Last events: %s\n", $runs, $seed, (hrtime(true) - $started) / 1e9, json_encode($outcomes));
