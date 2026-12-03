<?php

declare(strict_types=1);

namespace Raphp\Tests\Support;

use RuntimeException;

/**
 * Runs a program other than PHP (git, tar, ssh-keygen) to completion, for tests of the tools. An array command and
 * pipes, never a shell, like {@see ChildProcess}. Input is written whole before the output is read, so keep it small.
 */
final class Command
{
    /**
     * @param list<string> $command
     *
     * @return array{int, string, string} the exit code, standard output, standard error
     */
    public static function run(array $command, ?string $cwd = null, string $stdin = ''): array
    {
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
        if ($process === false) {
            throw new RuntimeException('could not start ' . $command[0]);
        }
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out, $err];
    }
}
