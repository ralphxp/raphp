<?php

declare(strict_types=1);

namespace Raphp\Http;

use Amp\Http\HttpStatus;
use InvalidArgumentException;
use Raphp\Async\Cancellation;
use Raphp\Http\Internal\MultipartReader;
use Raphp\Http\Server\HttpErrorException;
use Raphp\Http\Server\Request;

/**
 * Reads a form from a request (plan P9.3): `application/x-www-form-urlencoded` and `multipart/form-data`, with files.
 * The body is read as it arrives; a file goes to a temporary file chunk by chunk, so an upload is never held in memory
 * and one over its limit is refused as soon as it passes it.
 *
 * ```php
 * $form = (new FormReader())->read($request);
 * $title = $form->value('title');
 * $photo = $form->file('photo');           // an UploadedFile, or null
 * ```
 *
 * What cannot be read is refused with an `HttpErrorException`, which the server answers with its status: 415 for a body
 * that is not a form, 400 for a malformed one, 413 when a limit is passed. Raphp's own parser: Amp's form parser
 * refuses a form with an empty file input (what browsers send when no file is chosen) and misreads a field without `=`.
 */
final readonly class FormReader
{
    /**
     * @param int $maxBytes the largest body, everything included
     * @param int $maxTextBytes the most bytes of text fields together (names and values); also the largest urlencoded body
     * @param int $maxFields the most fields, files included
     * @param int $maxFiles the most files
     * @param int $maxFileBytes the largest file
     * @param string|null $uploadDirectory where files are written while the request is handled; null for the system's
     *                                     temporary folder (which may be in memory: `/tmp` often is)
     *
     * @throws InvalidArgumentException when a limit is below 1 (0 for `$maxFiles`) or the folder is not writable
     */
    public function __construct(
        private int $maxBytes = 16 * 1024 * 1024,
        private int $maxTextBytes = 1024 * 1024,
        private int $maxFields = 1000,
        private int $maxFiles = 10,
        private int $maxFileBytes = 8 * 1024 * 1024,
        private ?string $uploadDirectory = null,
    ) {
        foreach (['maxBytes' => $maxBytes, 'maxTextBytes' => $maxTextBytes, 'maxFields' => $maxFields, 'maxFileBytes' => $maxFileBytes] as $name => $value) {
            if ($value < 1) {
                throw new InvalidArgumentException("FormReader: {$name} must be at least 1, not {$value}");
            }
        }
        if ($maxFiles < 0) {
            throw new InvalidArgumentException("FormReader: maxFiles must be 0 or more, not {$maxFiles}");
        }
        if ($uploadDirectory !== null && (!is_dir($uploadDirectory) || !is_writable($uploadDirectory))) {
            throw new InvalidArgumentException("FormReader: the upload folder {$uploadDirectory} is not a writable folder");
        }
    }

    /**
     * A request's body can be read once: the form is kept on the request, and a second `read()` (yours, after the
     * {@see CsrfProtection} middleware read it for its token) returns the same `Form`.
     *
     * @throws HttpErrorException 415, 400 or 413, as above
     */
    public function read(Request $request, ?Cancellation $cancellation = null): Form
    {
        $read = $request->hasAttribute(Form::class) ? $request->getAttribute(Form::class) : null;
        if ($read instanceof Form) {
            return $read;
        }
        $form = $this->readForm($request, $cancellation);
        $request->setAttribute(Form::class, $form);

        return $form;
    }

    private function readForm(Request $request, ?Cancellation $cancellation): Form
    {
        $type = $request->getHeader('content-type') ?? '';
        $media = strtolower(trim(explode(';', $type, 2)[0]));
        if ($media === 'application/x-www-form-urlencoded') {
            return $this->readUrlEncoded($request, $cancellation);
        }
        if ($media === 'multipart/form-data') {
            if (preg_match('/;\s*boundary\s*=\s*(?:"([^"]{1,70})"|([^\s;"]{1,70}))/i', $type, $match) !== 1) {
                throw new HttpErrorException(HttpStatus::BAD_REQUEST, 'a multipart form needs a boundary');
            }

            return $this->readMultipart($request, $match[1] !== '' ? $match[1] : $match[2], $cancellation);
        }

        throw new HttpErrorException(HttpStatus::UNSUPPORTED_MEDIA_TYPE, 'not a form: send application/x-www-form-urlencoded or multipart/form-data');
    }

    private function readUrlEncoded(Request $request, ?Cancellation $cancellation): Form
    {
        $body = $request->getBody();
        $body->increaseSizeLimit($this->maxTextBytes);
        $text = '';
        while (null !== $chunk = $body->read($cancellation)) {
            $text .= $chunk;
            if (strlen($text) > $this->maxTextBytes) {
                throw new HttpErrorException(HttpStatus::PAYLOAD_TOO_LARGE, "the form is over {$this->maxTextBytes} bytes");
            }
        }
        $fields = [];
        $count = 0;
        foreach ($text === '' ? [] : explode('&', $text) as $pair) {
            if ($pair === '') {
                continue;
            }
            if (++$count > $this->maxFields) {
                throw new HttpErrorException(HttpStatus::PAYLOAD_TOO_LARGE, "the form has more than {$this->maxFields} fields");
            }
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $fields[urldecode($name)][] = urldecode($value);
        }

        return new Form($fields);
    }

    private function readMultipart(Request $request, string $boundary, ?Cancellation $cancellation): Form
    {
        $body = $request->getBody();
        $body->increaseSizeLimit($this->maxBytes);

        return (new MultipartReader($body, $boundary, [
            'maxBytes' => $this->maxBytes,
            'maxTextBytes' => $this->maxTextBytes,
            'maxFields' => $this->maxFields,
            'maxFiles' => $this->maxFiles,
            'maxFileBytes' => $this->maxFileBytes,
            'uploadDirectory' => $this->uploadDirectory ?? sys_get_temp_dir(),
        ], $cancellation))->read();
    }
}
