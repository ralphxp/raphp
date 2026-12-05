<?php

declare(strict_types=1);

namespace Raphp\Tests\Process;

use Raphp\Process\Internal\CommandProcess;

use function Raphp\Stream\buffer;

use Raphp\Tests\Support\AsyncTestCase;

/**
 * A command's input given as a file (F127): how Windows gives it, since PHP cannot write to a pipe there without
 * blocking. The same code runs here, with PHP itself as the command.
 */
final class CommandProcessTest extends AsyncTestCase
{
    private const string ECHO_INPUT = 'echo strlen($in = stream_get_contents(STDIN)), ":", md5($in);';

    /** @return list<string> the temporary input files there are now */
    private static function inputFiles(): array
    {
        $found = glob(sys_get_temp_dir() . '/raphp-in-*');

        return $found === false ? [] : $found;
    }

    public function testTheInputFileReachesTheCommandWholeAndIsDeletedWhenItIsClosed(): void
    {
        $input = str_repeat("line of input\n", 100_000); // 1.4 MB: far more than a pipe holds
        $before = self::inputFiles();

        $process = CommandProcess::start([PHP_BINARY, '-r', self::ECHO_INPUT], null, getenv(), inputFile: $input);
        self::assertNull($process->stdin, 'no pipe to write: the input is a file');
        $created = array_values(array_diff(self::inputFiles(), $before));
        self::assertCount(1, $created);
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertSame(0o600, fileperms($created[0]) & 0o777, 'the input is readable by this user only');
        }

        $output = buffer($process->stdout);
        self::assertSame(0, $process->join());
        $process->close();

        self::assertSame(strlen($input) . ':' . md5($input), $output);
        self::assertFileDoesNotExist($created[0]);
    }

    public function testAnEmptyInputIsTheNullDeviceAndMakesNoFile(): void
    {
        $before = self::inputFiles();

        $process = CommandProcess::start([PHP_BINARY, '-r', self::ECHO_INPUT], null, getenv(), inputFile: '');
        self::assertSame($before, self::inputFiles());
        $output = buffer($process->stdout);
        $process->join();
        $process->close();

        self::assertSame('0:' . md5(''), $output);
    }

    public function testWithoutAnInputFileTheInputIsAPipe(): void
    {
        $process = CommandProcess::start([PHP_BINARY, '-r', self::ECHO_INPUT], null, getenv());
        self::assertNotNull($process->stdin);
        $process->stdin->write('piped');
        $process->stdin->end();

        self::assertSame('5:' . md5('piped'), buffer($process->stdout));
        $process->join();
        $process->close();
    }

    public function testACommandThatCannotStartLeavesNoInputFileBehind(): void
    {
        $before = self::inputFiles();
        try {
            CommandProcess::start([sys_get_temp_dir() . '/raphp-no-such-program-' . bin2hex(random_bytes(4))], null, getenv(), inputFile: 'some input');
            self::fail('a program that does not exist started');
        } catch (\Raphp\Process\CommandException) {
        }

        self::assertSame($before, self::inputFiles());
    }
}
