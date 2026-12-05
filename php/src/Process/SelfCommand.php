<?php

declare(strict_types=1);

namespace Raphp\Process;

/**
 * The command that starts another copy of this very program (FRAMEWORK 5.1, decision D19).
 *
 * The executable is the running program as the system names it (`/proc/self/exe` on Linux, the system call on macOS
 * and Windows: {@see Internal\ExecutablePath}), because `PHP_BINARY` is empty inside a phpmicro binary. In a
 * standalone binary that executable is the whole program; under a plain PHP it is only the interpreter, so the entry
 * script has to be named as well.
 */
final readonly class SelfCommand
{
    public function __construct(
        /** a symbolic link to read instead of asking the system (tests) */
        private ?string $selfExecutable = null,
        private string $sapi = PHP_SAPI,
    ) {}

    /**
     * @param string|null $entryScript the script to run; needed unless this is a standalone binary
     *
     * @return list<string> the executable and the fixed arguments, ready for a command array
     *
     * @throws SpawnException when the executable cannot be found or a script is needed and not given
     */
    public function resolve(?string $entryScript = null): array
    {
        $executable = $this->selfExecutable === null ? Internal\ExecutablePath::find() : @readlink($this->selfExecutable);
        if ($executable === false || $executable === null) {
            throw new SpawnException('cannot tell which program is running: ' . ($this->selfExecutable ?? 'the system did not say') . ' cannot be read');
        }

        if ($this->sapi === 'micro') {
            return [$executable];
        }

        if ($entryScript === null || $entryScript === '') {
            throw new SpawnException('an entry script is needed to start a worker when this is not a standalone binary');
        }

        return [$executable, $entryScript];
    }
}
