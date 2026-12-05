<?php

declare(strict_types=1);

namespace Raphp\Tests\Process;

use PHPUnit\Framework\TestCase;
use Raphp\Process\Internal\ExecutableFinder;

/** How a program is found on each system (plan P10.13); Windows' rules are checked here on files of this system. */
final class ExecutableFinderTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/raphp-finder-' . bin2hex(random_bytes(4));
        mkdir("{$this->directory}/bin", 0o700, true);
        mkdir("{$this->directory}/other", 0o700, true);
        foreach (['bin/tool.exe', 'bin/script.cmd', 'other/tool', 'other/plain'] as $file) {
            touch("{$this->directory}/{$file}");
        }
        chmod("{$this->directory}/other/tool", 0o755);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->directory));
    }

    public function testOnWindowsPathIsSplitAtSemicolonsAndPathextIsTried(): void
    {
        $environment = ['Path' => "C:\\nowhere;{$this->directory}/bin", 'PATHEXT' => '.COM;.EXE;.BAT;.CMD'];

        self::assertSame("{$this->directory}/bin/tool.exe", ExecutableFinder::find('tool', $environment, system: 'Windows'), 'any case of Path; .exe added');
        self::assertSame("{$this->directory}/bin/script.cmd", ExecutableFinder::find('script', $environment, system: 'Windows'));
        self::assertSame("{$this->directory}/bin/tool.exe", ExecutableFinder::find('tool.exe', $environment, system: 'Windows'), 'a name with its extension as it is');
        self::assertNull(ExecutableFinder::find('missing', $environment, system: 'Windows'));
        self::assertSame("{$this->directory}/bin/tool.exe", ExecutableFinder::find('tool', ['PATH' => "{$this->directory}/bin"], system: 'Windows'), 'the default PATHEXT');
    }

    public function testOnWindowsASlashMakesAPathAndADriveLetterIsAbsolute(): void
    {
        self::assertSame("{$this->directory}/bin/tool.exe", ExecutableFinder::find('bin/tool', [], $this->directory, 'Windows'));
        self::assertNull(ExecutableFinder::find('Z:\\no\\such', [], $this->directory, 'Windows'), 'not joined to the working directory');
    }

    public function testElsewhereColonsSplitPathAndTheFileMustBeExecutable(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows has no executable bit to check');
        }
        $environment = ['PATH' => "/nowhere:{$this->directory}/other"];

        self::assertSame("{$this->directory}/other/tool", ExecutableFinder::find('tool', $environment, system: 'Linux'));
        self::assertNull(ExecutableFinder::find('plain', $environment, system: 'Linux'), 'not executable');
        self::assertNull(ExecutableFinder::find('tool', ['Path' => "{$this->directory}/other"], system: 'Linux'), 'PATH by its exact name');
    }
}
