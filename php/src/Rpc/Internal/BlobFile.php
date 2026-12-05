<?php

declare(strict_types=1);

namespace Raphp\Rpc\Internal;

use Raphp\Runtime\Libc\LibcException;

/**
 * Where a blob's bytes wait for the worker on a system without memory files (D98, plan P10.13: macOS, Windows, and
 * Linux off x86_64): a file in a folder of the master's own, `raphp-blobs-<pid>` in the temporary folder, readable by
 * this user only (0700, the file 0600 then 0400 once written). The file is deleted when the blob is let go, the folder
 * when the master ends.
 *
 * Nothing seals the file, unlike a memory file: another process of the same user could change it between the
 * master's write and the worker's read. That user is who the master and its workers run as, so it is the trust the
 * master already has. A worker checks what it opens: a plain file, of the size the reference says, in a folder that
 * belongs to this user and no one else can enter.
 *
 * Errors are {@see LibcException}s, as for a memory file, so a caller handles one kind.
 *
 * @internal
 */
final class BlobFile
{
    private const string NAME = '/\Araphp-blob-[0-9a-f]{16}\z/';

    /** @var list<string> the files that could not be deleted yet (Windows keeps a file a reader has open) */
    private static array $leftovers = [];

    private static bool $cleanupRegistered = false;

    private int $size = 0;

    /** @var resource|null */
    private $writer;

    private bool $deleted = false;

    /**
     * @param resource $writer
     */
    private function __construct(private readonly string $path, $writer)
    {
        $this->writer = $writer;
    }

    public function __destruct()
    {
        $this->close();
    }

    private function __clone() {}

    /**
     * The folder of a master's blob files.
     */
    public static function directory(int $pid): string
    {
        return rtrim(sys_get_temp_dir(), '/\\') . "/raphp-blobs-{$pid}";
    }

    /**
     * Makes an empty blob file, to be filled with {@see self::append()}.
     *
     * @throws LibcException when the folder or the file cannot be made, or the folder is not this user's own
     */
    public static function create(string $name, int $pid): self
    {
        if (preg_match(self::NAME, $name) !== 1) {
            throw new LibcException("\"{$name}\" is not a blob file's name");
        }
        $directory = self::directory($pid);
        if (!is_dir($directory) && !@mkdir($directory, 0o700) && !is_dir($directory)) {
            throw new LibcException("the blob folder {$directory} cannot be made");
        }
        self::checkDirectory($directory);
        self::registerCleanup($directory);

        $path = "{$directory}/{$name}";
        $writer = @fopen($path, 'xb'); // never an existing file
        if ($writer === false) {
            throw new LibcException("the blob file {$path} cannot be made");
        }
        @chmod($path, 0o600);

        return new self($path, $writer);
    }

    /**
     * Adds bytes at the end.
     *
     * @throws LibcException when the write fails (the disk is full, or the file was already written)
     */
    public function append(string $bytes): void
    {
        if ($this->writer === null) {
            throw new LibcException('the blob file was already written');
        }
        $length = strlen($bytes);
        for ($written = 0; $written < $length;) {
            $count = @fwrite($this->writer, substr($bytes, $written, 1 << 20));
            if ($count === false || $count === 0) {
                throw new LibcException("writing the blob file failed after {$written} of {$length} bytes");
            }
            $written += $count;
        }
        $this->size += $length;
    }

    /**
     * Ends the writing: the file is closed and made read-only. Not a seal: see the class.
     *
     * @throws LibcException when the file cannot be written out
     */
    public function seal(): void
    {
        if ($this->writer === null) {
            return;
        }
        $flushed = @fflush($this->writer);
        fclose($this->writer);
        $this->writer = null;
        if (!$flushed) {
            throw new LibcException('the blob file could not be written out');
        }
        @chmod($this->path, 0o400);
    }

    public function size(): int
    {
        return $this->size;
    }

    /**
     * Opens, read-only, a blob file of the master `$pid`.
     *
     * @return resource a readable stream at offset 0, its own; close it with `fclose()`
     *
     * @throws LibcException when the name is not a blob file's, the folder is not this user's own, or the file is not there
     */
    public static function openOf(int $pid, string $name)
    {
        if (preg_match(self::NAME, $name) !== 1) {
            throw new LibcException("\"{$name}\" is not a blob file's name");
        }
        $directory = self::directory($pid);
        self::checkDirectory($directory);
        $path = "{$directory}/{$name}";
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new LibcException("the blob file {$path} is not there (the master let it go)");
        }
        $stat = fstat($stream);
        if ($stat === false || ($stat['mode'] & 0o170000) !== 0o100000) {
            fclose($stream);

            throw new LibcException("{$path} is not a plain file");
        }

        return $stream;
    }

    /** Deletes the file; one a reader still has open on Windows is deleted when the master ends. */
    public function close(): void
    {
        if ($this->writer !== null) {
            fclose($this->writer);
            $this->writer = null;
        }
        if ($this->deleted) {
            return;
        }
        $this->deleted = true;
        @chmod($this->path, 0o600); // Windows does not delete a read-only file
        if (!@unlink($this->path) && is_file($this->path)) {
            self::$leftovers[] = $this->path;
        }
    }

    /**
     * @throws LibcException when the folder is not there, is a link, is not a folder, or (where there are owners and
     *                       modes) is not this user's alone
     */
    private static function checkDirectory(string $directory): void
    {
        if (!is_link($directory) && !file_exists($directory)) {
            throw new LibcException("the blob folder {$directory} is not there (no blob of that process)");
        }
        if (is_link($directory) || !is_dir($directory)) {
            throw new LibcException("the blob folder {$directory} is not a folder");
        }
        if (PHP_OS_FAMILY === 'Windows') {
            return; // the temporary folder is the user's own (%LOCALAPPDATA%\Temp)
        }
        $stat = @stat($directory);
        $owner = \function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        if ($stat === false || $stat['uid'] !== $owner || ($stat['mode'] & 0o077) !== 0) {
            throw new LibcException("the blob folder {$directory} is not this user's alone");
        }
    }

    private static function registerCleanup(string $directory): void
    {
        if (self::$cleanupRegistered) {
            return;
        }
        self::$cleanupRegistered = true;
        $owner = \Raphp\Process\Internal\Pid::current();
        register_shutdown_function(static function () use ($directory, $owner): void {
            if (\Raphp\Process\Internal\Pid::current() !== $owner) {
                return; // a forked child: the folder is its parent's
            }
            foreach (self::$leftovers as $path) {
                @chmod($path, 0o600);
                @unlink($path);
            }
            self::$leftovers = [];
            @rmdir($directory); // only when empty: blobs still held elsewhere in this process stay
        });
    }
}
