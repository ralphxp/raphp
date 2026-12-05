<?php

declare(strict_types=1);

namespace Raphp\Runtime\Libc;

use FFI;
use FFI\Exception as FfiException;

/**
 * Makes every open descriptor from a number up close-on-exec, so that a process started next inherits only the
 * descriptors it is explicitly given (R17, D51).
 *
 * Why it is needed: `proc_open` passes on every descriptor that is not close-on-exec. PHP itself leaves some like
 * that (the main script's file, the opcache lock, an epoll and an eventfd: F59), PHP's `php://fd/N` makes a
 * duplicate that is not (the shim's wake-up descriptor), and the window system's libraries in the shim open
 * connections that Raphp does not control. A sweep just before the start covers all of them, whoever made them.
 * The descriptors a child is meant to have (its standard streams, the channel on 3) are named in the
 * `proc_open` call, which gives them to the child whatever their own flag.
 *
 * It uses the `close_range(first, last, CLOSE_RANGE_CLOEXEC)` system call (Linux 5.11), through `syscall()` and not
 * glibc's wrapper (glibc 2.34): a standalone binary is built for glibc 2.17, and FFI resolves every declared function
 * when it loads, so a declared `close_range` alone would fail there (F75). Where the kernel lacks it, one `fcntl` per
 * descriptor listed in `/proc/self/fd`. A descriptor
 * another thread opens during the sweep is missed; libraries that open close-on-exec, as they should, never need it.
 *
 * On macOS (plan P10.13) there is no `close_range`: one `fcntl` per descriptor listed in `/dev/fd`, through the C
 * library the process already has. Windows has no descriptors to sweep: there it does nothing, and what a worker
 * inherits is the handles the master made inheritable (F123).
 */
final class DescriptorGuard
{
    private const int CLOSE_RANGE_CLOEXEC = 4;

    /** The system call's number on x86_64, the one architecture Raphp builds for so far. */
    private const int SYS_CLOSE_RANGE = 436;

    private const int F_GETFD = 1;

    private const int F_SETFD = 2;

    private const int FD_CLOEXEC = 1;

    private ?FFI $libc = null;

    /**
     * @param bool $useCloseRange false goes straight to the descriptor-by-descriptor way (the one for an older kernel; tests use it)
     * @param string $library the C library to load (tests give one that does not exist, to see what happens when libc is not usable)
     */
    public function __construct(
        private readonly bool $useCloseRange = true,
        private readonly ?string $library = PHP_OS_FAMILY === 'Linux' ? 'libc.so.6' : null,
        private readonly string $system = PHP_OS_FAMILY,
    ) {}

    /**
     * @param int $first the lowest descriptor to mark; 3 keeps standard input, output and error as they are
     *
     * @throws LibcException when libc cannot be used or neither way works
     */
    public function closeOnExecFrom(int $first = 3): void
    {
        if ($this->system === 'Windows') {
            return;
        }
        $libc = $this->libc();

        if ($this->system === 'Linux' && $this->useCloseRange && php_uname('m') === 'x86_64' && $libc->syscall(self::SYS_CLOSE_RANGE, $first, 0xFFFF_FFFF, self::CLOSE_RANGE_CLOEXEC) === 0) {
            return;
        }

        // An older kernel, or macOS: do it one descriptor at a time.
        $entries = @scandir('/proc/self/fd');
        if ($entries === false) {
            $entries = @scandir('/dev/fd'); // macOS and the BSDs
        }
        if ($entries === false) {
            throw new LibcException('close_range is not available and neither /proc/self/fd nor /dev/fd can be read');
        }

        foreach ($entries as $entry) {
            if (!ctype_digit($entry) || (int) $entry < $first) {
                continue;
            }

            $descriptor = (int) $entry;
            $flags = $libc->fcntl($descriptor, self::F_GETFD);
            if (is_int($flags) && $flags >= 0) {
                $libc->fcntl($descriptor, self::F_SETFD, $flags | self::FD_CLOEXEC); // the listing's own handle may be gone: that failure is harmless
            }
        }
    }

    /**
     * @throws LibcException
     */
    private function libc(): FFI
    {
        if ($this->libc !== null) {
            return $this->libc;
        }

        if (!extension_loaded('ffi')) {
            throw new LibcException('ext-ffi is required to keep descriptors from reaching started processes');
        }

        try {
            $this->libc = $this->system === 'Linux'
                ? FFI::cdef('long syscall(long number, ...); int fcntl(int fd, int cmd, ...);', $this->library)
                : FFI::cdef('int fcntl(int fd, int cmd, ...);', $this->library);
        } catch (FfiException $exception) {
            $library = $this->library ?? 'the C library';

            throw new LibcException("{$library} could not be loaded: " . $exception->getMessage(), 0, $exception);
        }

        return $this->libc;
    }
}
