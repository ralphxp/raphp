<?php

declare(strict_types=1);

namespace Raphp\Rpc;

use InvalidArgumentException;
use JsonSerializable;
use LogicException;
use Raphp\Async\Cancellation;
use Raphp\Error\InvalidParamsException;
use Raphp\Runtime\Libc\LibcException;
use Raphp\Runtime\Libc\MemoryFile;
use Raphp\Stream\ReadableStream;
use Raphp\Stream\StreamException;

/**
 * A payload too large for a message, passed to a worker beside it (plan P8.3): the master writes it into a memory
 * file, the call carries only a reference, and the worker reads the file through `/proc`. Neither side holds it whole
 * unless it asks to, and the 8 MiB line limit does not apply.
 *
 * ```php
 * // master
 * $sha = $supervisor->call('importer', 'ingest', ['file' => Blob::fromStream($upload, maxBytes: 1 << 30)]);
 *
 * // worker
 * #[RpcMethod('ingest')]
 * public function ingest(Blob $file): string { foreach ($file->stream() as $chunk) { ... } }
 * ```
 *
 * - **From the master to its workers only.** A worker accepts a blob only from its parent process; a worker's own
 *   blobs are not sent back (a later step, if needed).
 * - **Keep the blob until the call returns.** The memory file lives as long as the `Blob` object (it is closed when
 *   the object goes, or by {@see self::close()}); a worker that reads after that is refused, never given another file
 *   (the reference names the file, and the name is checked).
 * - Its memory is the kernel's (shared memory of the master), not PHP's: it does not count against `memory_limit`.
 * - Not in a worker restricted by Landlock: it may not look into its parent's descriptors (F91).
 * - On x86_64 Linux a memory file (ext-ffi, like {@see MemoryFile}). Elsewhere, on macOS, Windows and other Linux
 *   machines (D98, plan P10.13), a file in a folder of the master's own in the temporary folder, readable by this user
 *   only, deleted when the blob is let go: there it is not sealed, and its bytes are on disk rather than in memory.
 */
final class Blob implements JsonSerializable
{
    /** The key of the reference in a call's parameters. */
    public const string MARKER = '$raphp.blob';

    /**
     * @param array{pid: int, fd?: int, name: string} $where without `fd`, a blob file ({@see Internal\BlobFile})
     */
    private function __construct(private MemoryFile|Internal\BlobFile|null $file, private readonly int $size, private readonly array $where) {}

    /**
     * @throws LibcException when memory files cannot be made here
     */
    public static function fromString(string $bytes): self
    {
        $name = self::newName();
        $file = self::store($name);
        $file->append($bytes);
        $file->seal();

        return self::made($file, $name);
    }

    /**
     * Copies a stream into a new blob, a chunk at a time: the stream is never held whole.
     *
     * @throws InvalidArgumentException when the stream has more than `$maxBytes`
     * @throws LibcException when memory files cannot be made here
     * @throws StreamException when the stream fails
     */
    public static function fromStream(ReadableStream $source, int $maxBytes, ?Cancellation $cancellation = null): self
    {
        $name = self::newName();
        $file = self::store($name);
        while (($chunk = $source->read($cancellation)) !== null) {
            if ($file->size() + strlen($chunk) > $maxBytes) {
                $file->close();

                throw new InvalidArgumentException("the stream has more than {$maxBytes} bytes");
            }
            $file->append($chunk);
        }
        $file->seal();

        return self::made($file, $name);
    }

    /**
     * The blob a request's parameter refers to, in the worker: the reference is checked (from the parent process,
     * the named memory file, the size announced) before it is taken.
     *
     * @throws InvalidParamsException when the value is not a blob reference this process can read
     */
    public static function fromParam(mixed $value): self
    {
        $where = is_array($value) ? ($value[self::MARKER] ?? null) : null;
        if (!is_array($where) || !is_int($where['pid'] ?? null) || (array_key_exists('fd', $where) && !is_int($where['fd'])) || !is_string($where['name'] ?? null) || !is_int($where['size'] ?? null)
            || $where['size'] < 0 || preg_match('/\Araphp-blob-[0-9a-f]{16}\z/', $where['name']) !== 1) {
            throw new InvalidParamsException('not a blob reference');
        }
        // Windows cannot tell the parent: there the channel's one-time token has proven the master (OrphanGuard).
        if (\function_exists('posix_getppid') && $where['pid'] !== posix_getppid()) {
            throw new InvalidParamsException('a blob is taken only from the parent process');
        }
        $blob = new self(null, $where['size'], is_int($where['fd'] ?? null)
            ? ['pid' => $where['pid'], 'fd' => $where['fd'], 'name' => $where['name']]
            : ['pid' => $where['pid'], 'name' => $where['name']]);
        try {
            $stream = $blob->open();
        } catch (LibcException $error) {
            throw new InvalidParamsException('the blob cannot be read: ' . $error->getMessage());
        }
        $stat = fstat($stream);
        fclose($stream);
        if ($stat === false || $stat['size'] !== $where['size']) {
            throw new InvalidParamsException('the blob is not the size its reference says');
        }

        return $blob;
    }

    private function __clone() {}

    public function size(): int
    {
        return $this->size;
    }

    /**
     * The bytes, as a stream read a chunk (1 MiB) at a time, from the start; each call gives a new stream.
     *
     * @throws LibcException when the memory file is gone (the master let the blob go)
     */
    public function stream(): ReadableStream
    {
        return new Internal\BlobStream($this->open(), $this->size);
    }

    /**
     * The bytes as one string: the whole payload in memory, once. Prefer {@see self::stream()} for large ones.
     *
     * @throws LibcException
     * @throws StreamException
     */
    public function buffer(): string
    {
        $bytes = '';
        foreach ($this->stream() as $chunk) {
            $bytes .= $chunk;
        }

        return $bytes;
    }

    /** Lets the memory file or the blob file go (the master's side; nothing in a worker). */
    public function close(): void
    {
        $this->file?->close();
        $this->file = null;
    }

    /**
     * The reference a call carries.
     *
     * @return array{'$raphp.blob': array{pid: int, fd?: int, name: string, size: int}}
     *
     * @throws LogicException for a blob that was received, or closed: only the process that made it can send it
     */
    public function jsonSerialize(): array
    {
        if ($this->file === null) {
            throw new LogicException('only an open blob made in this process can be sent');
        }

        return [self::MARKER => [...$this->where, 'size' => $this->size]];
    }

    /**
     * @return resource
     *
     * @throws LibcException
     */
    private function open()
    {
        return isset($this->where['fd'])
            ? MemoryFile::openOf($this->where['pid'], $this->where['fd'], $this->where['name'])
            : Internal\BlobFile::openOf($this->where['pid'], $this->where['name']);
    }

    /**
     * A memory file on x86_64 Linux, a blob file elsewhere (D98).
     *
     * @throws LibcException
     */
    private static function store(string $name): MemoryFile|Internal\BlobFile
    {
        return PHP_OS_FAMILY === 'Linux' && php_uname('m') === 'x86_64'
            ? MemoryFile::createEmpty($name)
            : Internal\BlobFile::create($name, \Raphp\Process\Internal\Pid::current());
    }

    /**
     * @throws LibcException
     */
    private static function made(MemoryFile|Internal\BlobFile $file, string $name): self
    {
        $pid = \Raphp\Process\Internal\Pid::current();

        return new self($file, $file->size(), $file instanceof MemoryFile
            ? ['pid' => $pid, 'fd' => $file->descriptor(), 'name' => $name]
            : ['pid' => $pid, 'name' => $name]);
    }

    private static function newName(): string
    {
        return 'raphp-blob-' . bin2hex(random_bytes(8));
    }
}
