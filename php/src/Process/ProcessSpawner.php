<?php

declare(strict_types=1);

namespace Raphp\Process;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Raphp\Async\CancelledException;
use Raphp\Async\TimeoutCancellation;
use Raphp\Ipc\Transport\StreamTransport;
use Raphp\Runtime\Libc\DescriptorGuard;
use Raphp\Runtime\Libc\LibcException;
use Raphp\Stream\ReadableResourceStream;

/**
 * Starts worker processes (FRAMEWORK 5.1). This is the only code allowed to call `proc_open`.
 *
 * - **An array command, never a string** (finding F2): the worker is then the master's own child,
 *   not a child of `/bin/sh`, so the kernel's parent-death signal is tied to the right process.
 *   `amphp/process` was not used because it wraps every command in a shell script and takes
 *   descriptor 3 for itself (F18, D18).
 * - **The channel is descriptor 3**, from {@see ChannelFactory}; the master closes its copy of the
 *   worker's end right after the process starts, so end of input reaches the worker when the
 *   master goes away. On Windows, where a child gets only its standard streams, the worker connects
 *   back to the master over loopback with a one-time token instead ({@see LoopbackChannel}, P10.13).
 * - **Descriptors 0 to 2:** stdin is the null device; stdout and stderr are pipes that are read
 *   from the start to the end of the process ({@see OutputCapture}).
 * - **Nothing else is inherited** (R17, D51): just before the start, every descriptor of the master from 3 up is
 *   marked close-on-exec ({@see DescriptorGuard}), so the worker has only what the call below names.
 * - **The command line** gets `--role=worker`, `--name=<name>` and `--parent-pid=<this pid>`, which
 *   the worker passes to {@see OrphanGuard}.
 */
final readonly class ProcessSpawner
{
    public function __construct(
        private ChannelFactory $channels,
        private LoggerInterface $logger,
        private DescriptorGuard $descriptors = new DescriptorGuard(),
    ) {}

    /**
     * @throws SpawnException when the channel cannot be made, descriptors cannot be kept from the worker (no FFI or libc), or the process cannot be started
     */
    public function spawn(WorkerSpec $spec): WorkerHandle
    {
        $parentPid = $spec->parentPid ?? getmypid();
        if ($parentPid === false) {
            throw new SpawnException('this process cannot tell its own pid, so a worker cannot be told who its parent is');
        }

        $loopback = $this->channels->usesLoopback() ? $this->channels->createLoopback() : null;
        $channel = $loopback === null ? $this->channels->create() : null;

        $arguments = [
            ...$spec->command,
            '--role=worker',
            "--name={$spec->name}",
            "--parent-pid={$parentPid}",
        ];
        if (!$spec->armDeathSignal) {
            $arguments[] = '--no-pdeathsig';
        }

        array_push($arguments, ...$spec->extraArguments);

        // R17, D51: whatever the master holds (the shim's descriptors, the window system's, PHP's own) must not
        // reach the worker. Only the descriptors named below are given to it.
        try {
            $this->descriptors->closeOnExecFrom();
        } catch (LibcException $exception) {
            if ($channel !== null) {
                fclose($channel->child);
                fclose($channel->parent);
            }
            $loopback?->close();

            throw new SpawnException("could not start the worker \"{$spec->name}\": {$exception->getMessage()}", 0, $exception);
        }

        $pipes = [];
        error_clear_last();
        $process = @proc_open(
            $arguments,
            (PHP_OS_FAMILY === 'Windows'
                ? [0 => ['file', 'NUL', 'r'], 1 => ['socket'], 2 => ['socket']] // a worker is PHP, which takes sockets (F124, F126)
                : [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']])
                + ($channel === null ? [] : [3 => $channel->child]) + $spec->inherit,
            $pipes,
            $spec->cwd,
            [...getenv(), ...$spec->environment, ...$loopback?->environment() ?? []],
        );

        // The master must not keep the worker's end: only then does the worker see end of input
        // when the master goes away.
        if ($channel !== null) {
            fclose($channel->child);
        }

        if ($process === false) {
            if ($channel !== null) {
                fclose($channel->parent);
            }
            $loopback?->close();
            $reason = error_get_last()['message'] ?? 'unknown error';

            throw new SpawnException("could not start the worker \"{$spec->name}\": {$reason}");
        }

        // Its output is read from the start: a worker that writes before it connects must not fill a pipe and stall.
        $status = proc_get_status($process);
        if (PHP_OS_FAMILY === 'Windows' && $spec->armDeathSignal && Internal\WindowsJob::shared()?->assign($status['pid']) !== true) {
            $this->logger->warning('the worker could not be tied to its master: it may outlive it', ['worker' => $spec->name, 'pid' => $status['pid']]);
        }
        $stdout = new OutputCapture(new ReadableResourceStream($pipes[1]), $spec->name, 'stdout', LogLevel::INFO, $this->logger);
        $stderr = new OutputCapture(new ReadableResourceStream($pipes[2]), $spec->name, 'stderr', LogLevel::WARNING, $this->logger);

        if ($loopback !== null) {
            try {
                $transport = $loopback->accept(static fn(): bool => proc_get_status($process)['running'], $spec->connectTimeout);
            } catch (SpawnException $exception) {
                proc_terminate($process);
                // What the worker said on its way out, read before the streams go: proc_close() closes them, and a
                // watcher left on a closed stream breaks the event loop's next wait.
                try {
                    $stderr->await(new TimeoutCancellation(0.5));
                } catch (CancelledException) {
                }
                $said = trim($stderr->recent());
                $stdout->close();
                $stderr->close();
                proc_close($process);

                throw new SpawnException("could not start the worker \"{$spec->name}\": {$exception->getMessage()}" . ($said === '' ? '' : "; it wrote: {$said}"), 0, $exception);
            } finally {
                $loopback->close();
            }
        } else {
            $transport = StreamTransport::fromResource($channel->parent);
        }

        $this->logger->info('worker started', ['worker' => $spec->name, 'pid' => $status['pid']]);

        return new WorkerHandle($spec->name, $status['pid'], $process, $transport, $stdout, $stderr, $this->logger);
    }
}
