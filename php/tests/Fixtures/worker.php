<?php

/**
 * Worker fixture for the process tests. It is started by the real spawner, with the standard
 * command line (--role=worker --name=<name> --parent-pid=<pid>) and the channel on descriptor 3.
 *
 * Test-only flags: --fail-start (exit at once), --hang-start (start, never say hello), --slow-start=<seconds> (say hello late), --marker=<file> (leave that file behind when SIGTERM arrives), --no-pdeathsig (do not ask the kernel for a signal when the master dies) and
 * --ignore-eof (stay alive when the channel closes, so only a signal can end the worker).
 *
 * It answers these methods: trace-log, spin, die, sleep, bloat, argv, env, cwd, stdin, raw, pid, ppid, echo, fds, say, flood, exit, busy, handler-term,
 * ignore-term, fork-holder. A timer of 40 seconds ends it whatever happens, so a failed test
 * never leaves a stray process behind.
 */

declare(strict_types=1);

use Psr\Log\NullLogger;
use Raphp\Async\Cancellation;

use function Raphp\Async\delay;

use Raphp\Core\Container\Container;
use Raphp\Rpc\Attribute\RpcMethod;
use Raphp\Rpc\AttributeHandlers;
use Raphp\Rpc\Blob;
use Raphp\Rpc\HandlerRegistry;
use Raphp\Rpc\MethodCatalog;
use Raphp\Rpc\RpcPeerOptions;
use Raphp\Rpc\RpcRequest;
use Raphp\Worker\WorkerArguments;
use Raphp\Worker\WorkerRuntime;
use Revolt\EventLoop;

require __DIR__ . '/../../../vendor/autoload.php';

/**
 * Memory a worker was asked to keep, so the memory tests can make it grow.
 */
/** Blob handlers (P8.3). */
final class BlobService
{
    /** @return array{size: int, sha256: string, chunks: int, largest: int, peak_growth: int} */
    #[RpcMethod('blob.digest')]
    public function digest(Blob $data): array
    {
        return self::digestOf($data);
    }

    /** @return array{size: int, sha256: string, chunks: int, largest: int, peak_growth: int} */
    public static function digestOf(Blob $blob): array
    {
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $hash = hash_init('sha256');
        $chunks = 0;
        $largest = 0;
        foreach ($blob->stream() as $chunk) {
            hash_update($hash, $chunk);
            ++$chunks;
            $largest = max($largest, strlen($chunk));
        }

        return ['size' => $blob->size(), 'sha256' => hash_final($hash), 'chunks' => $chunks, 'largest' => $largest, 'peak_growth' => memory_get_peak_usage() - $before];
    }
}

final class Hoard
{
    /** @var list<string> */
    public static array $items = [];
}

function currentPid(): int
{
    $pid = getmypid();

    return $pid === false ? 1 : $pid;
}

// A fixture that is left behind ends on its own: an alarm signal where there is one, a timer of the loop elsewhere
// (Windows), which a loop kept busy delays, as the alarm would not.
if (\function_exists('pcntl_alarm')) {
    pcntl_alarm(40);
} else {
    EventLoop::unreference(EventLoop::delay(40, static function (): never {
        exit(124);
    }));
}

try {
    $arguments = WorkerArguments::parse($argv ?? []);
} catch (\InvalidArgumentException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");

    exit(2);
}

$options = $arguments->options;
$name = $arguments->name;

if (isset($options['fail-start'])) {
    exit(5); // a worker that cannot start, for the restart tests
}

if (isset($options['hang-start'])) {
    sleep(30); // a worker that starts but never says hello (the 40 second alarm ends it anyway)
}

if (isset($options['slow-start']) && is_numeric($options['slow-start'])) {
    usleep((int) ((float) $options['slow-start'] * 1_000_000)); // says hello late (P8.4: the definition's handshake timeout)
}

if (isset($options['marker'])) {
    // Proof of which signal arrived: a SIGTERM handler that leaves a file behind. SIGKILL cannot be caught.
    EventLoop::onSignal(SIGTERM, static function () use ($options): never {
        file_put_contents($options['marker'], 'sigterm');

        exit(0);
    });
}

$handlers = new HandlerRegistry();
$handlers->register('argv', static fn(): array => array_slice($argv ?? [], 1));
$handlers->register('env', static function (RpcRequest $request): ?string {
    $variable = $request->params['name'] ?? '';
    $value = is_string($variable) ? getenv($variable) : false;

    return $value === false ? null : $value;
});
$handlers->register('cwd', static fn(): string|false => getcwd());
$handlers->register('stdin', static fn(): string => (string) stream_get_contents(STDIN));
$handlers->register('raw', static function (RpcRequest $request): null {
    $out = $request->params['out'] ?? '';
    $err = $request->params['err'] ?? '';
    fwrite(STDOUT, is_string($out) ? $out : '');
    fwrite(STDERR, is_string($err) ? $err : '');

    return null;
});
$handlers->register('die', static function (): never {
    if (\function_exists('posix_kill')) {
        posix_kill(currentPid(), SIGKILL);
    }

    exit(137); // Windows: no signal, so an end as abrupt as PHP allows
});
$handlers->register('sleep', static function (RpcRequest $request, ?Cancellation $cancellation): string {
    $seconds = $request->params['seconds'] ?? 0;
    delay(is_int($seconds) || is_float($seconds) ? (float) $seconds : 0.0, true, $cancellation);

    return 'slept';
});
$handlers->register('count', static function (RpcRequest $request, ?Cancellation $cancellation): int {
    // Reports progress `steps` times, `pause` seconds apart: {"done": i, "total": steps}.
    $steps = $request->params['steps'] ?? 3;
    $pause = $request->params['pause'] ?? 0.01;
    $steps = is_int($steps) ? $steps : 3;
    for ($i = 1; $i <= $steps; ++$i) {
        delay(is_int($pause) || is_float($pause) ? (float) $pause : 0.01, true, $cancellation);
        $request->progress->report(['done' => $i, 'total' => $steps]);
    }

    return $steps;
});
$handlers->register('sleep-pid', static function (RpcRequest $request, ?Cancellation $cancellation): int {
    $seconds = $request->params['seconds'] ?? 0;
    delay(is_int($seconds) || is_float($seconds) ? (float) $seconds : 0.0, true, $cancellation);

    return currentPid();
});
$handlers->register('record-term', static function (RpcRequest $request): string {
    $path = $request->params['path'] ?? '';
    // Through the loop, like the real code: a plain pcntl_signal() handler is delayed while the loop is idle under ext-uv (F55).
    EventLoop::onSignal(SIGTERM, static function () use ($path): void {
        file_put_contents(is_string($path) ? $path : '/dev/null', 'sigterm'); // noted, and ignored: the worker keeps running
    });
    delay(0.02); // the watcher is armed on the next tick; answer after it

    return 'ok';
});
$handlers->register('bloat', static function (RpcRequest $request): int {
    $bytes = $request->params['bytes'] ?? 0;
    Hoard::$items[] = str_repeat('x', is_int($bytes) ? $bytes : 0);

    return currentPid();
});
$handlers->register('pid', static fn(): int => currentPid());
// tracing (P9.7): a log line to stderr, written in the caller's trace, and the trace context the handler saw
$handlers->register('trace-log', static function (): ?array {
    (new Raphp\Core\Logging\LoggerFactory())->create(Raphp\Core\Logging\LogLevel::Info, channel: 'worker')->info('worker did its part');
    $context = Raphp\Tracing\Trace::current();

    return $context === null ? null : [$context->traceId, $context->spanId, $context->parentSpanId];
});
$handlers->register('ppid', static fn(): int => \function_exists('posix_getppid') ? posix_getppid() : -1);
$handlers->register('echo', static fn(RpcRequest $request): array => $request->params);
$handlers->register('fds', static function (): array {
    $fds = [];
    $entries = scandir('/proc/self/fd');
    foreach ($entries === false ? [] : $entries as $fd) {
        $target = $fd === '.' || $fd === '..' ? false : @readlink("/proc/self/fd/{$fd}");
        if ($target !== false) {
            $fds[$fd] = $target;
        }
    }

    return $fds;
});
$handlers->register('say', static function (RpcRequest $request): null {
    $out = $request->params['out'] ?? '';
    $err = $request->params['err'] ?? '';
    fwrite(STDOUT, (is_string($out) ? $out : '') . "\n");
    fwrite(STDERR, (is_string($err) ? $err : '') . "\n");

    return null;
});
$handlers->register('flood', static function (RpcRequest $request): int {
    $bytes = $request->params['bytes'] ?? 0;
    $bytes = is_int($bytes) ? $bytes : 0;
    $line = str_repeat('x', 99) . "\n";
    for ($written = 0; $written < $bytes; $written += 100) {
        fwrite(STDOUT, $line);
    }

    return $bytes;
});
$handlers->register('exit', static function (RpcRequest $request): null {
    $code = $request->params['code'] ?? 0;
    $code = is_int($code) ? $code : 0;
    EventLoop::delay(0.01, static function () use ($code): never {
        exit($code);
    });

    return null;
});
$handlers->register('busy', static function (): string {
    if (\function_exists('pcntl_signal')) { // Windows has no signals: the supervisor ends it with TerminateProcess
        EventLoop::onSignal(SIGTERM, static function (): never {
            exit(0);
        });
    }
    EventLoop::delay(0.05, static function (): void {
        for ($spin = 0; $spin >= 0; $spin = ($spin + 1) % PHP_INT_MAX) {
            // a worker whose loop is busy and never gets back to it
        }
    });

    return 'busy';
});
$handlers->register('spin', static function (): string {
    // Busy, with no signal handler installed at all: the default SIGTERM action must still end it.
    EventLoop::delay(0.05, static function (): void {
        for ($spin = 0; $spin >= 0; $spin = ($spin + 1) % PHP_INT_MAX) {
            // never returns to the loop
        }
    });

    return 'spinning';
});
$handlers->register('handler-term', static function (): string {
    EventLoop::onSignal(SIGTERM, static function (): never {
        exit(0);
    });
    delay(0.02); // Revolt arms a signal watcher on the next tick: answer only once the handler can run, or a quick SIGTERM kills the worker instead

    return 'ok';
});
$handlers->register('ignore-term', static function (): string {
    pcntl_signal(SIGTERM, SIG_IGN);

    return 'ok';
});
$handlers->register('fork-holder', static function (): int {
    $child = pcntl_fork();
    if ($child === 0) {
        sleep(3); // holds the inherited output pipes open for a while, then ends
        exit(0);
    }

    return $child;
});

// Blobs (P8.3): a handler with a typed Blob parameter, through the attribute handlers, and a closure that takes one
// with Blob::fromParam(). Both read it as a stream and report what they saw and what it cost them.
(new AttributeHandlers(new Container()))->register($handlers, MethodCatalog::fromClasses([BlobService::class]));
$handlers->register('blob-closure', static function (RpcRequest $request): array {
    $blob = Blob::fromParam($request->params['data'] ?? null);

    return BlobService::digestOf($blob);
});
$handlers->register('blob-later', static function (RpcRequest $request): string {
    // Keeps the reference, and tries it again after the master let the blob go (the test closes it in between).
    $wait = $request->params['wait'] ?? 0.2;
    delay(is_int($wait) || is_float($wait) ? (float) $wait : 0.2);
    try {
        Blob::fromParam($request->params['data'] ?? null)->buffer();

        return 'read';
    } catch (\Raphp\Error\InvalidParamsException $refused) {
        return 'refused: ' . $refused->getMessage();
    }
});

$handshakeTimeout = (float) ($options['handshake-timeout'] ?? 10.0);
$exitCode = (new WorkerRuntime(new NullLogger(), new RpcPeerOptions(handshakeTimeout: $handshakeTimeout)))->run($arguments, $handlers);

if (isset($options['ignore-eof'])) {
    delay(3600.0); // only a signal (or the 40 second alarm) ends the worker
}

exit($exitCode);
