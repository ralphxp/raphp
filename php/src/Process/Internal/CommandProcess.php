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
    /** Null when the input was given as a file ({@see self::start()}'s `$inputFile`). */
    public readonly ?WritableResourceStream $stdin;

    public readonly ReadableResourceStream $stdout;

    public readonly ReadableResourceStream $stderr;

    /** The exit code, 128 + n for a command ended by signal n; null while it runs. */
    private ?int $exitCode = null;

    /**
     * @param resource $process
     * @param resource|null $stdin
     * @param resource $stdout
     * @param resource $stderr
     */
    private function __construct(private $process, public readonly int $pid, mixed $stdin, mixed $stdout, mixed $stderr, private readonly ?string $inputPath = null)
    {
        $this->stdin = $stdin === null ? null : new WritableResourceStream($stdin);
        $this->stdout = new ReadableResourceStream($stdout);
        $this->stderr = new ReadableResourceStream($stderr);
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $environment the whole environment of the command
     * @param bool $ownGroup Windows: start it in a process group of its own (Ctrl+C in the console does not reach it)
     * @param string|null $inputFile the whole input, given as a file to read rather than through a pipe; there is then no
     *                               `stdin` stream. Windows uses it: PHP cannot write to a pipe there without blocking,
     *                               and a command that fills its output before it reads its input would wait forever
     *                               for a master stuck in that write (F127)
     *
     * @throws CommandException when it cannot be started
     */
    public static function start(array $command, ?string $workingDirectory, array $environment, bool $ownGroup = false, ?string $inputFile = null): self
    {
        // Pipes on every system, Windows too: a program of the MSYS or Cygwin runtime (sh, the coreutils, many ports)
        // cannot use a socket as a standard stream there (F126). Reading them without blocking is the stream's work.
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        foreach (PHP_OS_FAMILY === 'Windows' ? [] : self::openDescriptors() as $descriptor) {
            $descriptors[$descriptor] = ['file', '/dev/null', 'r'];
        }
        $inputPath = null;
        if ($inputFile !== null) {
            if ($inputFile === '') {
                $descriptors[0] = ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'];
            } else {
                $inputPath = self::inputFile($inputFile);
                $descriptors[0] = ['file', $inputPath, 'r'];
            }
        }
        $pipes = [];
        error_clear_last();
        $process = @proc_open($command, $descriptors, $pipes, $workingDirectory, $environment, $ownGroup ? ['create_process_group' => true] : null);
        if ($process === false) {
            if ($inputPath !== null) {
                @unlink($inputPath);
            }

            throw new CommandException(error_get_last()['message'] ?? 'proc_open failed');
        }

        return new self($process, proc_get_status($process)['pid'], $pipes[0] ?? null, $pipes[1], $pipes[2], $inputPath);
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
        $this->stdin?->close();
        $this->stdout->close();
        $this->stderr->close();
        if ($this->poll() !== null && is_resource($this->process)) {
            proc_close($this->process);
        }
        if ($this->inputPath !== null) {
            @unlink($this->inputPath); // after the command: Windows does not delete a file another process has open
        }
    }

    /**
     * Writes the input to a new file of this user's only. Named here, not by `tempnam()`, which keeps only three
     * letters of the prefix on Windows; opened with `x`, so a file already there is never written into.
     *
     * @throws CommandException when it cannot be written
     */
    private static function inputFile(string $input): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'raphp-in-' . bin2hex(random_bytes(8));
        $file = @fopen($path, 'xb');
        if ($file === false) {
            throw new CommandException('the input could not be written to a temporary file');
        }
        @chmod($path, 0o600);
        $written = @fwrite($file, $input);
        fclose($file);
        if ($written !== strlen($input)) {
            @unlink($path);

            throw new CommandException('the input could not be written to a temporary file');
        }

        return $path;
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
