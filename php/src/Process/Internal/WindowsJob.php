<?php

declare(strict_types=1);

namespace Raphp\Process\Internal;

use FFI;
use FFI\CData;
use FFI\Exception as FfiException;

/**
 * Windows' way for workers to die with their master (plan P10.13; Linux uses the parent-death signal): one job object
 * per master, set to kill every process in it when the job's last handle closes, and each worker put in it when it
 * starts. The master holds the handle until it ends, however it ends, so its workers never outlive it.
 *
 * @internal
 */
final class WindowsJob
{
    private const int JOB_OBJECT_EXTENDED_LIMIT_INFORMATION = 9;

    private const int JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE = 0x2000;

    private const int PROCESS_SET_QUOTA = 0x0100;

    private const int PROCESS_TERMINATE = 0x0001;

    private static ?self $shared = null;

    private function __construct(private readonly FFI $kernel, private readonly CData $job) {}

    /** The master's job, made on first use; null where there is none (not Windows, or FFI unusable). */
    public static function shared(): ?self
    {
        if (self::$shared !== null || PHP_OS_FAMILY !== 'Windows' || !extension_loaded('ffi')) {
            return self::$shared;
        }
        try {
            $kernel = FFI::cdef(<<<'C'
                typedef struct {
                    int64_t perProcessUserTimeLimit; int64_t perJobUserTimeLimit; uint32_t limitFlags;
                    uint64_t minimumWorkingSetSize; uint64_t maximumWorkingSetSize; uint32_t activeProcessLimit;
                    uint64_t affinity; uint32_t priorityClass; uint32_t schedulingClass;
                } BASIC_LIMITS;
                typedef struct {
                    BASIC_LIMITS basic; uint64_t io[6];
                    uint64_t processMemoryLimit; uint64_t jobMemoryLimit; uint64_t peakProcessMemoryUsed; uint64_t peakJobMemoryUsed;
                } EXTENDED_LIMITS;
                void *CreateJobObjectW(void *attributes, void *name);
                int SetInformationJobObject(void *job, int informationClass, void *information, unsigned long length);
                int AssignProcessToJobObject(void *job, void *process);
                void *OpenProcess(unsigned long access, int inherit, unsigned long pid);
                int CloseHandle(void *handle);
                C, 'kernel32.dll');
        } catch (FfiException) {
            return null;
        }
        $job = $kernel->CreateJobObjectW(null, null);
        if (!$job instanceof CData) {
            return null;
        }
        $limits = $kernel->new('EXTENDED_LIMITS');
        $limits->basic->limitFlags = self::JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE;
        if ($kernel->SetInformationJobObject($job, self::JOB_OBJECT_EXTENDED_LIMIT_INFORMATION, FFI::addr($limits), FFI::sizeof($limits)) === 0) {
            $kernel->CloseHandle($job);

            return null;
        }

        return self::$shared = new self($kernel, $job);
    }

    /** Puts a process in the job; false when it could not be (it may have ended already). */
    public function assign(int $pid): bool
    {
        $process = $this->kernel->OpenProcess(self::PROCESS_SET_QUOTA | self::PROCESS_TERMINATE, 0, $pid);
        if (!$process instanceof CData) {
            return false;
        }
        try {
            return $this->kernel->AssignProcessToJobObject($this->job, $process) !== 0;
        } finally {
            $this->kernel->CloseHandle($process);
        }
    }
}
