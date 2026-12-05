<?php

declare(strict_types=1);

namespace Raphp\Supervisor\Internal;

use FFI;
use FFI\Exception as FfiException;

/**
 * How much memory a process holds (its resident set): `/proc/<pid>/status` on Linux, `proc_pidinfo` on macOS,
 * `K32GetProcessMemoryInfo` on Windows (plan P10.13). Null where it cannot be told; the supervisor's memory limit
 * then does not apply to that worker.
 *
 * @internal
 */
final class ProcessMemory
{
    private ?FFI $native = null;

    private bool $tried = false;

    public function __construct(private readonly string $procRoot = '/proc', private readonly string $system = PHP_OS_FAMILY) {}

    /**
     * The resident set size in bytes, or null when the process or the file cannot be read.
     */
    public function residentBytes(int $pid): ?int
    {
        return match ($this->system) {
            'Darwin' => $this->darwin($pid),
            'Windows' => $this->windows($pid),
            default => $this->linux($pid),
        };
    }

    private function linux(int $pid): ?int
    {
        $status = @file_get_contents("{$this->procRoot}/{$pid}/status");
        if ($status === false || preg_match('/^VmRSS:\s+(\d+)\s+kB$/m', $status, $found) !== 1) {
            return null;
        }

        return (int) $found[1] * 1024;
    }

    private function darwin(int $pid): ?int
    {
        $c = $this->native('int proc_pidinfo(int pid, int flavor, uint64_t arg, void *buffer, int buffersize);', null);
        if ($c === null) {
            return null;
        }
        $info = $c->new('uint64_t[12]'); // struct proc_taskinfo: 96 bytes, the resident size second
        if ($c->proc_pidinfo($pid, 4, 0, $info, 96) !== 96) { // PROC_PIDTASKINFO
            return null;
        }
        $resident = $info[1];

        return is_int($resident) ? $resident : null;
    }

    private function windows(int $pid): ?int
    {
        $c = $this->native(<<<'C'
            void *OpenProcess(unsigned long access, int inherit, unsigned long pid);
            int K32GetProcessMemoryInfo(void *process, void *counters, unsigned long size);
            int CloseHandle(void *handle);
            C, 'kernel32.dll');
        if ($c === null) {
            return null;
        }
        $process = $c->OpenProcess(0x1000, 0, $pid); // PROCESS_QUERY_LIMITED_INFORMATION
        if ($process === null) {
            return null;
        }
        try {
            // PROCESS_MEMORY_COUNTERS: cb and PageFaultCount (4 bytes each), then SIZE_T fields; WorkingSetSize third
            $counters = $c->new('uint64_t[9]');
            if ($c->K32GetProcessMemoryInfo($process, $counters, 72) === 0) {
                return null;
            }
            $workingSet = $counters[2];

            return is_int($workingSet) ? $workingSet : null;
        } finally {
            $c->CloseHandle($process);
        }
    }

    private function native(string $declaration, ?string $library): ?FFI
    {
        if (!$this->tried) {
            $this->tried = true;
            if (extension_loaded('ffi')) {
                try {
                    $this->native = FFI::cdef($declaration, $library);
                } catch (FfiException) {
                }
            }
        }

        return $this->native;
    }
}
