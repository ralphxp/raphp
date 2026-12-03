<?php

declare(strict_types=1);

namespace Raphp\Http;

use RuntimeException;

/**
 * A file sent in a form (plan P9.3), already written to a temporary file by {@see FormReader}. The temporary file is
 * deleted when this object goes away (at the end of the request, as a rule) unless {@see self::moveTo()} kept it.
 *
 * The name and type are what the browser said, not facts: never use the name as a path, and check the content
 * yourself when the type matters.
 */
final class UploadedFile
{
    private bool $kept = false;

    /** @internal made by {@see FormReader} */
    public function __construct(
        private readonly string $field,
        private readonly string $clientName,
        private readonly string $clientType,
        private string $path,
        private readonly int $size,
    ) {}

    public function __destruct()
    {
        if (!$this->kept && is_file($this->path)) {
            @unlink($this->path);
        }
    }

    /** The form field it came in. */
    public function field(): string
    {
        return $this->field;
    }

    /** The file name the browser sent, without any folder part. Untrusted: show it, never build a path from it. */
    public function clientName(): string
    {
        return $this->clientName;
    }

    /** The media type the browser sent (`application/octet-stream` when none). Untrusted. */
    public function clientType(): string
    {
        return $this->clientType;
    }

    /** Its size in bytes. */
    public function size(): int
    {
        return $this->size;
    }

    /** Where it is now: a temporary file until {@see self::moveTo()}. Read it with `Filesystem::openRead()`. */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * Moves it to `$path` and keeps it there. A rename, so it is quick when `$path` is on the same filesystem as the
     * upload folder; across filesystems PHP copies it, which stops the event loop for a large file.
     *
     * @throws RuntimeException when it cannot be moved
     */
    public function moveTo(string $path): void
    {
        if (!@rename($this->path, $path)) {
            throw new RuntimeException("the upload \"{$this->clientName}\" could not be moved to {$path}: " . (error_get_last()['message'] ?? 'unknown error'));
        }
        $this->path = $path;
        $this->kept = true;
    }
}
