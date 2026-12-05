<?php

declare(strict_types=1);

namespace Raphp\Http\Internal;

use Raphp\Async\Cancellation;
use Raphp\Http\Form;
use Raphp\Http\FormReader;
use Raphp\Http\HttpStatus;
use Raphp\Http\Server\HttpErrorException;
use Raphp\Http\Server\RequestBody;
use Raphp\Http\UploadedFile;
use Throwable;

/**
 * One `multipart/form-data` body, read as it arrives (plan P9.3), for {@see FormReader}. Text fields are kept in
 * memory up to their limit; a file is written to a temporary file piece by piece and refused as soon as it is too large.
 *
 * @internal
 */
final class MultipartReader
{
    /** The largest header block of one part. */
    public const int PART_HEADER_BYTES = 8192;

    /** What has been read and not yet used. */
    private string $buffer = '';

    private int $received = 0;

    private int $textBytes = 0;

    private readonly string $delimiter;

    /** @param array{maxBytes: int, maxTextBytes: int, maxFields: int, maxFiles: int, maxFileBytes: int, uploadDirectory: string} $limits */
    public function __construct(
        private readonly RequestBody $body,
        string $boundary,
        private readonly array $limits,
        private readonly ?Cancellation $cancellation,
    ) {
        $this->delimiter = "\r\n--{$boundary}";
    }

    /** @throws HttpErrorException 400 when it is malformed, 413 when a limit is passed */
    public function read(): Form
    {
        // The first delimiter may come without its CRLF: start with one, so every delimiter looks the same.
        $this->buffer = "\r\n";
        $at = $this->find($this->delimiter, 'no first boundary');
        $this->buffer = substr($this->buffer, $at + strlen($this->delimiter));

        $fields = $files = [];
        $count = $fileCount = 0;
        while (true) {
            while (strlen($this->buffer) < 2) {
                if (!$this->more()) {
                    throw self::malformed('it ends without its closing boundary');
                }
            }
            if (str_starts_with($this->buffer, '--')) {
                break; // the closing delimiter; whatever follows is ignored
            }
            [$name, $filename, $type] = $this->head();
            if (++$count > $this->limits['maxFields']) {
                throw new HttpErrorException(HttpStatus::PAYLOAD_TOO_LARGE, "the form has more than {$this->limits['maxFields']} fields");
            }
            if ($filename === null) {
                $fields[$name][] = $this->text($name);
            } elseif ($filename === '') {
                $this->content(static function (string $piece): void {}); // a file input left empty: nothing to keep
            } else {
                if (++$fileCount > $this->limits['maxFiles']) {
                    throw new HttpErrorException(HttpStatus::PAYLOAD_TOO_LARGE, "the form has more than {$this->limits['maxFiles']} files");
                }
                $files[$name][] = $this->file($name, $filename, $type ?? 'application/octet-stream');
            }
        }

        return new Form($fields, $files);
    }

    /**
     * The head of the next part: from the CRLF after its delimiter to the blank line (a part may have no header).
     *
     * @return array{string, string|null, string|null} its name, file name (null: a text field) and content type
     */
    private function head(): array
    {
        $end = $this->find("\r\n\r\n", 'a part has no end to its headers');
        // the line break after the delimiter (spaces may come before it), then header lines each ending in a line break
        $head = ltrim(substr($this->buffer, 0, $end + 2), " \t");
        if (!str_starts_with($head, "\r\n")) {
            throw self::malformed('no line break after a boundary');
        }
        $this->buffer = substr($this->buffer, $end + 4);

        return self::part(rtrim(substr($head, 2), "\r\n")) ?? throw self::malformed('a part has no form-data name');
    }

    private function text(string $name): string
    {
        $text = '';
        $this->textBytes += strlen($name);
        $this->content(function (string $piece) use (&$text): void {
            $this->textBytes += strlen($piece);
            if ($this->textBytes > $this->limits['maxTextBytes']) {
                throw new HttpErrorException(HttpStatus::PAYLOAD_TOO_LARGE, "the form's text is over {$this->limits['maxTextBytes']} bytes");
            }
            $text .= $piece;
        });

        return $text;
    }

    private function file(string $name, string $filename, string $type): UploadedFile
    {
        $path = @tempnam($this->limits['uploadDirectory'], 'raphp-upload-');
        $handle = is_string($path) ? @fopen($path, 'wb') : false;
        if ($path === false || $handle === false) {
            if (is_string($path)) {
                @unlink($path);
            }

            throw new HttpErrorException(HttpStatus::INTERNAL_SERVER_ERROR, 'the upload could not be stored');
        }
        $size = 0;
        try {
            $this->content(function (string $piece) use ($handle, &$size, $filename): void {
                $size += strlen($piece);
                if ($size > $this->limits['maxFileBytes']) {
                    throw new HttpErrorException(HttpStatus::PAYLOAD_TOO_LARGE, "the file \"{$filename}\" is over {$this->limits['maxFileBytes']} bytes");
                }
                if (@fwrite($handle, $piece) !== strlen($piece)) {
                    throw new HttpErrorException(HttpStatus::INTERNAL_SERVER_ERROR, 'the upload could not be stored');
                }
            });
        } catch (Throwable $error) {
            fclose($handle);
            @unlink($path);

            throw $error;
        }
        fclose($handle);

        // from here on the object owns the temporary file, and deletes it when it goes away
        return new UploadedFile($name, $filename, $type, $path, $size);
    }

    /**
     * Hands the part's content to `$take` in pieces, up to the next delimiter, keeping back what could be the start of
     * one.
     *
     * @param \Closure(string): void $take
     */
    private function content(\Closure $take): void
    {
        $keep = strlen($this->delimiter) - 1;
        while (true) {
            $at = strpos($this->buffer, $this->delimiter);
            if ($at !== false) {
                break;
            }
            if (strlen($this->buffer) > $keep) {
                $take(substr($this->buffer, 0, -$keep));
                $this->buffer = substr($this->buffer, -$keep);
            }
            if (!$this->more()) {
                throw self::malformed('it ends inside a part');
            }
        }
        if ($at > 0) {
            $take(substr($this->buffer, 0, $at));
        }
        $this->buffer = substr($this->buffer, $at + strlen($this->delimiter));
    }

    /** Reads on until `$needle` is in the buffer within the first {@see self::PART_HEADER_BYTES}; where it is. */
    private function find(string $needle, string $missing): int
    {
        while (true) {
            $at = strpos($this->buffer, $needle);
            if ($at !== false && $at <= self::PART_HEADER_BYTES) {
                return $at;
            }
            if ($at !== false || strlen($this->buffer) > self::PART_HEADER_BYTES || !$this->more()) {
                throw self::malformed($missing);
            }
        }
    }

    /** Reads the next chunk into the buffer; false at the end of the body. */
    private function more(): bool
    {
        $chunk = $this->body->read($this->cancellation);
        if ($chunk === null) {
            return false;
        }
        $this->received += strlen($chunk);
        if ($this->received > $this->limits['maxBytes']) {
            throw new HttpErrorException(HttpStatus::PAYLOAD_TOO_LARGE, "the form is over {$this->limits['maxBytes']} bytes");
        }
        $this->buffer .= $chunk;

        return true;
    }

    private static function malformed(string $why): HttpErrorException
    {
        return new HttpErrorException(HttpStatus::BAD_REQUEST, "malformed multipart form: {$why}");
    }

    /**
     * The name, file name and content type of a part, from its headers; null when it has no form-data name.
     *
     * @return array{string, string|null, string|null}|null
     */
    private static function part(string $headers): ?array
    {
        $disposition = $type = null;
        foreach ($headers === '' ? [] : explode("\r\n", $headers) as $line) {
            [$key, $value] = array_pad(explode(':', $line, 2), 2, '');
            match (strtolower(trim($key))) {
                'content-disposition' => $disposition = trim($value),
                'content-type' => $type = trim($value),
                default => null,
            };
        }
        if ($disposition === null || preg_match('/\Aform-data\s*(;|\z)/i', $disposition) !== 1) {
            return null;
        }
        preg_match_all('/;\s*([A-Za-z0-9*_.-]+)\s*=\s*("[^"]*"|[^;\s]*)/', $disposition, $parameters, PREG_SET_ORDER);
        $values = [];
        foreach ($parameters as [, $key, $value]) {
            // browsers write " CR LF in a name as %22 %0D %0A (the HTML standard), and never escape with a backslash, so
            // a Windows path keeps its backslashes
            $values[strtolower($key)] = str_ireplace(['%22', '%0D', '%0A'], ['"', "\r", "\n"], str_starts_with($value, '"') ? substr($value, 1, -1) : $value);
        }
        $name = $values['name'] ?? '';
        if ($name === '') {
            return null;
        }
        $filename = $values['filename'] ?? null;
        if (preg_match("/\\AUTF-8''(.*)\\z/i", $values['filename*'] ?? '', $match) === 1) {
            $filename = rawurldecode($match[1]);
        }
        if ($filename !== null) {
            $filename = basename(str_replace('\\', '/', $filename)); // some browsers send the whole local path
        }

        return [$name, $filename, $type];
    }
}
