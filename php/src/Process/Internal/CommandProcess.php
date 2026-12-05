<?php

declare(strict_types=1);

namespace Raphp\Process\Internal;

use Raphp\Async\Cancellation;

use function Raphp\Async\delay;

use Raphp\Process\CommandException;
use Raphp\Stream\ReadableResourceStream;
use Raphp\Stream\WritableResourceStream;

/**
 * One command started for {@see \Raphp\Process\ProcessRunner} (plan P10.10, in place of amphp/process): `proc_open`
 * with an array command (no shell), its standard input, output and error as pipes read and written without blocking,
 * and its end found by polling `proc_get_status`, quickly at first and then every 50 ms at most, as
 * {@see \Raphp\Process\WorkerHandle} does.
 *
 * Every other descriptor this process has open is replaced in the command by `/dev/null`, so the command inherits
 * none of the master's sockets, files or event-loop descriptors (R17), whether or not they are close-on-exec.
 *
 * @internal
 */
final class CommandProcess
{
    public readonly WritableResourceStream $stdin;

    public readonly ReadableResourceStream $stdout;

    public readonly ReadableResourceStream $stderr;

    /** The exit code, 128 + n for a command ended by signal n; null while it runs. */
    private ?int $exitCode = null;

    /**
     * @param resource $process
     * @param resource $stdin
     * @param resource $stdout
     * @param resource $stderr
     */
    private function __construct(private $process, public readonly int $pid, mixed $stdin, mixed $stdout, mixed $stderr)
    {
        $this->stdin = new WritableResourceStream($stdin);
        $this->stdout = new ReadableResourceStream($stdout);
        $this->stderr = new ReadableResourceStream($stderr);
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $environment the whole environment of the command
     * @param bool $ownGroup Windows: start it in a process group of its own (Ctrl+C in the console does not reach it)
     *
     * @throws CommandException when it cannot be started
     */
    public static function start(array $command, ?string $workingDirectory, array $environment, bool $ownGroup = false): self
    {
        // Windows cannot read or write a pipe without blocking: there the command gets the ends of socket pairs, which
        // the event loop can wait on (plan P10.13).
        $descriptors = PHP_OS_FAMILY === 'Windows'
            ? [0 => ['socket'], 1 => ['socket'], 2 => ['socket']]
            : [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        foreach (PHP_OS_FAMILY === 'Windows' ? [] : self::openDescriptors() as $descriptor) {
            $descriptors[$descriptor] = ['file', '/dev/null', 'r'];
        }
        $pipes = [];
        error_clear_last();
        $process = @proc_open($command, $descriptors, $pipes, $workingDirectory, $environment, $ownGroup ? ['create_process_group' => true] : null);
        if ($process === false) {
            throw new CommandException(error_get_last()['message'] ?? 'proc_open failed');
        }

        return new self($process, proc_get_status($process)['pid'], $pipes[0], $pipes[1], $pipes[2]);
    }

    /**
     * Waits for the command to end and returns its exit code (128 + n when signal n ended it).
     *
     * @throws \Raphp\Async\CancelledException when `$cancellation` comes first; the command keeps running
     */
    public function join(?Cancellation $cancellation = null): int
    {
        $interval = 0.001;
        while (true) {
            $code = $this->poll();
            if ($code !== null) {
                return $code;
            }
            delay($interval, true, $cancellation);
            $interval = min($interval * 1.5, 0.05);
        }
    }

    /** Frees the process handle once it has ended. */
    public function close(): void
    {
        $this->stdin->close();
        $this->stdout->close();
        $this->stderr->close();
        if ($this->poll() !== null && is_resource($this->process)) {
            proc_close($this->process);
        }
    }

    private function poll(): ?int
    {
        if ($this->exitCode !== null || !is_resource($this->process)) {
            return $this->exitCode;
        }
        $status = proc_get_status($this->process); // reaps it once it has ended: only this class asks (R18)
        if ($status['running']) {
            return null;
        }

        return $this->exitCode = $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
    }

    /**
     * This process's open descriptors from 3 up: `/proc/self/fd` on Linux, `/dev/fd` on macOS and the BSDs.
     *
     * @return list<int>
     */
    private static function openDescriptors(): array
    {
        foreach (['/proc/self/fd', '/dev/fd'] as $directory) {
            $entries = @scandir($directory);
            if ($entries !== false) {
                return array_values(array_filter(array_map(intval(...), array_filter($entries, ctype_digit(...))), static fn(int $fd): bool => $fd > 2));
            }
        }

        return [];
    }
}
