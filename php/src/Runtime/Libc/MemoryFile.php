<?php

declare(strict_types=1);

namespace Raphp\Runtime\Libc;

use FFI;
use FFI\Exception as FfiException;

/**
 * A file that lives only in memory (`memfd_create`), so that a native library carried inside a standalone binary can
 * be loaded without being written to a disk (plan P6.5): `dlopen` of `/proc/self/fd/N` loads it. Proven in Phase 0
 * (P0.7) for the headless shim.
 *
 * The descriptor is close-on-exec (`MFD_CLOEXEC`): a worker started later never inherits it. `memfd_create` is
 * called through `syscall()`, because glibc's wrapper came only in 2.27 and a standalone binary is built for 2.17
 * (F75). x86_64 only, like the binaries.
 *
 * Once filled, a memory file is **sealed** (P8.4): no one, this process included, can write, grow or shrink it any more,
 * even through `/proc/PID/fd/N` opened for writing, so what was checked (a shim's checksum, a blob's size) stays what
 * is used. {@see self::create()} seals; a file filled with {@see self::append()} is sealed by {@see self::seal()}, and
 * {@see self::openOf()} takes only a sealed one. An object holding a descriptor cannot be cloned: a copy would close
 * it a second time, perhaps when its number belongs to another file.
 */
final class MemoryFile
{
    private const int SYS_MEMFD_CREATE = 319;

    private const int MFD_CLOEXEC = 1;

    private const int MFD_ALLOW_SEALING = 2;

    private const int F_ADD_SEALS = 1033;

    private const int F_GET_SEALS = 1034;

    /** F_SEAL_SEAL, F_SEAL_SHRINK, F_SEAL_GROW, F_SEAL_WRITE: no more seals, no change of size or bytes. */
    private const int SEALS = 1 | 2 | 4 | 8;

    private const int O_NONBLOCK = 0o4000;

    private const int O_RDONLY_CLOEXEC = 0o2000000;

    private int $size = 0;

    private ?int $descriptor;

    private function __construct(int $descriptor, private readonly FFI $libc)
    {
        $this->descriptor = $descriptor;
    }

    public function __destruct()
    {
        $this->close();
    }

    private function __clone() {}

    /**
     * Makes a memory file holding `$bytes`.
     *
     * @throws LibcException when memory files cannot be made here (another architecture, an old kernel, no FFI)
     */
    public static function create(string $name, string $bytes, string $library = 'libc.so.6'): self
    {
        $file = self::createEmpty($name, $library);
        $file->append($bytes);
        $file->seal();

        return $file;
    }

    /**
     * Makes an empty memory file, to be filled with {@see self::append()} (plan P8.3: a payload written piece by
     * piece, never held whole).
     *
     * @throws LibcException when memory files cannot be made here (another architecture, an old kernel, no FFI)
     */
    public static function createEmpty(string $name, string $library = 'libc.so.6'): self
    {
        $libc = self::libc($library);
        $descriptor = $libc->syscall(self::SYS_MEMFD_CREATE, $name, self::MFD_CLOEXEC | self::MFD_ALLOW_SEALING);
        if (!is_int($descriptor) || $descriptor < 0) {
            throw new LibcException('memfd_create failed (the kernel may be older than 3.17, or not allow it)');
        }

        return new self($descriptor, $libc);
    }

    /**
     * Adds bytes at the end.
     *
     * @throws LibcException when the write fails (out of memory, or closed)
     */
    public function append(string $bytes): void
    {
        $descriptor = $this->descriptor();
        $length = strlen($bytes);
        for ($written = 0; $written < $length;) {
            $chunk = substr($bytes, $written, 1 << 20);
            $count = $this->libc->write($descriptor, $chunk, strlen($chunk));
            if (!is_int($count) || $count <= 0) {
                throw new LibcException("writing the memory file failed after {$written} of {$length} bytes");
            }
            $written += $count;
        }
        $this->size += $length;
    }

    /**
     * Seals the file: from now on no one can write, grow or shrink it, nor change the seals.
     *
     * @throws LibcException when the kernel refuses (it is closed, or someone holds a writable shared mapping of it)
     */
    public function seal(): void
    {
        if ($this->libc->fcntl($this->descriptor(), self::F_ADD_SEALS, self::SEALS) !== 0) {
            throw new LibcException('the memory file could not be sealed');
        }
    }

    /** The bytes written so far. */
    public function size(): int
    {
        return $this->size;
    }

    /** @throws LibcException when it is closed */
    public function descriptor(): int
    {
        return $this->descriptor ?? throw new LibcException('the memory file is closed');
    }

    /**
     * Opens, read-only, a memory file that another process of this user holds: `/proc/PID/fd/FD`. What was opened is
     * then checked, not the path again: a sealed memory file called `$name` (the number could otherwise have been
     * reused for another file of that process, even between a check and the open).
     * PHP's own `fopen()` cannot open such a link (F76), so `open()` goes through FFI and PHP gets a copy of the
     * descriptor (`php://fd`).
     *
     * @return resource a readable stream at offset 0, its own; close it with `fclose()`
     *
     * @throws LibcException when it is not there, is not that memory file, or cannot be opened
     */
    public static function openOf(int $pid, int $descriptor, string $name, string $library = 'libc.so.6')
    {
        $path = "/proc/{$pid}/fd/{$descriptor}";
        $libc = self::libc($library);
        // Non-blocking: a number reused for a FIFO must not hang the open. Checked below through what was opened.
        $mine = $libc->open($path, self::O_RDONLY_CLOEXEC | self::O_NONBLOCK);
        if (!is_int($mine) || $mine < 0) {
            // Closed, or not visible: a process in a Landlock domain may not look into the descriptors of one outside it (F91).
            throw new LibcException("{$path} cannot be looked at (the file was closed, or this process may not see the other's descriptors)");
        }
        try {
            $target = @readlink("/proc/self/fd/{$mine}");
            if ($target !== "/memfd:{$name}" && $target !== "/memfd:{$name} (deleted)") {
                throw new LibcException("{$path} is not the memory file \"{$name}\" (closed, and its number taken by another file)");
            }
            $seals = $libc->fcntl($mine, self::F_GET_SEALS);
            if (!is_int($seals) || $seals < 0 || ($seals & self::SEALS) !== self::SEALS) {
                throw new LibcException("the memory file \"{$name}\" is not sealed: it could change after it is checked");
            }
            $stream = @fopen("php://fd/{$mine}", 'rb');   // a dup() of $mine
        } finally {
            $libc->close($mine);
        }
        if ($stream === false) {
            throw new LibcException("{$path} cannot be opened as a stream");
        }

        return $stream;
    }

    /** @throws LibcException */
    private static function libc(string $library): FFI
    {
        if (php_uname('m') !== 'x86_64') {
            throw new LibcException('memory files are made only on x86_64 so far, not on ' . php_uname('m'));
        }
        if (!extension_loaded('ffi')) {
            throw new LibcException('ext-ffi is required for memory files');
        }

        try {
            return FFI::cdef('long syscall(long number, ...); long write(int fd, const char *buf, unsigned long count); int close(int fd); int open(const char *path, int flags, ...); int fcntl(int fd, int cmd, ...);', $library);
        } catch (FfiException $exception) {
            throw new LibcException("{$library} could not be loaded: " . $exception->getMessage(), 0, $exception);
        }
    }

    /** The path through which the file can be opened or loaded while it is open. */
    public function path(): string
    {
        if ($this->descriptor === null) {
            throw new LibcException('the memory file is closed');
        }

        return "/proc/self/fd/{$this->descriptor}";
    }

    /** Lets the descriptor go; a library already loaded from it stays loaded. */
    public function close(): void
    {
        if ($this->descriptor !== null) {
            $this->libc->close($this->descriptor);
            $this->descriptor = null;
        }
    }
}
