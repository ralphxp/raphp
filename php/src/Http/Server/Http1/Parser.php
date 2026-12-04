<?php

declare(strict_types=1);

namespace Raphp\Http\Server\Http1;

/**
 * An HTTP/1.1 request parser (RFC 9112), fed bytes as they arrive. Each `feed()` returns what the bytes completed, in
 * order: a {@see RequestHead}, body pieces (strings), `true` at the end of a request, or a {@see ParseError} after which
 * the parser takes nothing more. After the end of a request it pauses: bytes fed are kept, and the next request is
 * read when `next()` is called, so pipelined requests are taken one at a time, and the bytes after an upgrade request
 * stay for the protocol it switches to ({@see self::rest()}).
 *
 * It is strict where leniency lets a request be read two ways by two servers (request smuggling): a bare LF, obsolete
 * line folding, whitespace before a header's colon, `Transfer-Encoding` with `Content-Length`, lengths that differ, a
 * coding other than `chunked`, a malformed chunk and trailers are all refused.
 *
 * @internal
 */
final class Parser
{
    private const int HEAD = 0;

    private const int FIXED = 1;

    private const int CHUNK_SIZE = 2;

    private const int CHUNK_DATA = 3;

    private const int CHUNK_END = 4;

    private const int TRAILERS = 5;

    private const int FAILED = 6;

    /** The characters of a token (RFC 9110), for strspn(). */
    private const string TOKEN_CHARS = "!#$%&'*+-.^_`|~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz";

    /** The control characters a header value may not hold (HTAB is allowed), for strcspn(). */
    private const string VALUE_CONTROLS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F";

    private string $buffer = '';

    private int $state = self::HEAD;

    /** Bytes of the body still to come: of the fixed body, or of the current chunk. */
    private int $remaining = 0;

    /** Bytes the current request's head and chunk lines have taken, against the head limit. */
    private int $lineBytes = 0;

    /** The request just read has ended: `true` is given before anything else. */
    private bool $pendingEnd = false;

    /** After the end of a request, until `next()`. */
    private bool $paused = false;

    /**
     * @param int $headerBytes the most a request's head may take, the request line included
     * @param int $headerCount the most header lines a request may have
     */
    public function __construct(private readonly int $headerBytes = 32 * 1024, private readonly int $headerCount = 100) {}

    /** @return list<RequestHead|string|true|ParseError> */
    public function feed(string $bytes): array
    {
        if ($this->state === self::FAILED) {
            return [];
        }
        $this->buffer .= $bytes;
        if ($this->paused) {
            return [];
        }
        $out = [];
        while (true) {
            if ($this->pendingEnd) {
                $this->pendingEnd = false;
                $this->paused = true;
                $out[] = true;

                return $out;
            }
            $event = match ($this->state) {
                self::HEAD => $this->head(),
                self::FIXED => $this->fixed(),
                self::CHUNK_SIZE => $this->chunkSize(),
                self::CHUNK_DATA => $this->chunkData(),
                self::CHUNK_END => $this->chunkEnd(),
                self::TRAILERS => $this->trailers(),
                default => null,
            };
            if ($event === null) {
                return $out;
            }
            if ($event !== false) {
                $out[] = $event;
            }
            if ($event === true) {
                return $out; // paused until next()
            }
            if ($event instanceof ParseError) {
                $this->state = self::FAILED;
                $this->buffer = '';

                return $out;
            }
        }
    }

    /**
     * Reads the next request from the bytes kept, after the end of one.
     *
     * @return list<RequestHead|string|true|ParseError>
     */
    public function next(): array
    {
        $this->paused = false;

        return $this->feed('');
    }

    /** Bytes received but not parsed yet (those after a request, when its connection is handed over: an upgrade). */
    public function rest(): string
    {
        return $this->buffer;
    }

    /** @return RequestHead|ParseError|false|null false: an empty line skipped; null: more bytes needed */
    private function head(): RequestHead|ParseError|false|null
    {
        // Empty lines before a request are skipped (RFC 9112 2.2), a bare LF among them is not.
        if (str_starts_with($this->buffer, "\r\n")) {
            $this->buffer = substr($this->buffer, 2);

            return false;
        }
        $end = strpos($this->buffer, "\r\n\r\n");
        if ($end === false) {
            if (strlen($this->buffer) > $this->headerBytes) {
                return self::fail(strpos($this->buffer, "\r\n") === false ? 414 : 431, 'the request head is over its limit of ' . $this->headerBytes . ' bytes');
            }
            // refused at once, so a client sending bare line ends cannot hold the connection open waiting for CRLF CRLF
            if (preg_match('/(?<!\r)\n|\r(?=[^\n])/', $this->buffer) === 1) {
                return self::fail(400, 'a line ends with a bare LF or CR');
            }

            return null;
        }
        if ($end + 4 > $this->headerBytes) {
            return self::fail(431, 'the request head is over its limit of ' . $this->headerBytes . ' bytes');
        }
        $raw = substr($this->buffer, 0, $end);
        $this->buffer = substr($this->buffer, $end + 4);
        if (preg_match('/(?<!\r)\n|\r(?!\n)/', $raw) === 1) {
            return self::fail(400, 'a line ends with a bare LF or CR');
        }
        $lines = explode("\r\n", $raw);
        $requestLine = array_shift($lines);
        if (preg_match('#\A([^ ]+) ([^ ]+) HTTP/(\d)\.(\d)\z#', $requestLine, $match) !== 1) {
            return self::fail(400, 'not a request line');
        }
        [, $method, $target, $major, $minor] = $match;
        if ($major !== '1' || ($minor !== '0' && $minor !== '1')) {
            return self::fail(505, "HTTP/{$major}.{$minor} is not spoken here");
        }
        if (strspn($method, self::TOKEN_CHARS) !== strlen($method)) {
            return self::fail(400, 'the method is not a token');
        }
        if (preg_match('/[\x00-\x20\x7F]/', $target) === 1) {
            return self::fail(400, 'the request target holds a control character');
        }
        if (count($lines) > $this->headerCount) {
            return self::fail(431, "more than {$this->headerCount} header lines");
        }
        $headers = [];
        $lengths = [];
        $codings = [];
        foreach ($lines as $line) {
            if ($line === '' || $line[0] === ' ' || $line[0] === "\t") {
                return self::fail(400, 'obsolete line folding is not accepted');
            }
            $colon = strpos($line, ':');
            if ($colon === false || $colon === 0) {
                return self::fail(400, 'a header line without a name and a colon');
            }
            $name = substr($line, 0, $colon);
            if (strspn($name, self::TOKEN_CHARS) !== $colon) {
                return self::fail(400, 'a header name is not a token (whitespace before the colon?)');
            }
            $value = trim(substr($line, $colon + 1), " \t");
            if (strcspn($value, self::VALUE_CONTROLS) !== strlen($value)) {
                return self::fail(400, "the value of the header {$name} holds a control character");
            }
            $headers[] = [$name, $value];
            $lower = strtolower($name);
            if ($lower === 'content-length') {
                foreach (explode(',', $value) as $length) {
                    $lengths[] = trim($length, " \t");
                }
            } elseif ($lower === 'transfer-encoding') {
                foreach (explode(',', $value) as $coding) {
                    $coding = strtolower(trim($coding, " \t"));
                    if ($coding !== '') {
                        $codings[] = $coding;
                    }
                }
            }
        }

        $chunked = false;
        $length = null;
        if ($codings !== []) {
            if ($lengths !== []) {
                return self::fail(400, 'Transfer-Encoding and Content-Length together');
            }
            if ($minor === '0') {
                return self::fail(400, 'Transfer-Encoding in an HTTP/1.0 request');
            }
            if ($codings !== ['chunked']) {
                return self::fail(501, 'only the chunked transfer coding is accepted, once');
            }
            $chunked = true;
        } elseif ($lengths !== []) {
            foreach ($lengths as $one) {
                if (preg_match('/\A\d{1,18}\z/', $one) !== 1) {
                    return self::fail(400, 'Content-Length is not a number');
                }
            }
            if (count(array_unique(array_map('intval', $lengths))) !== 1) {
                return self::fail(400, 'Content-Length values that differ');
            }
            $length = (int) $lengths[0];
        }

        if ($chunked) {
            $this->state = self::CHUNK_SIZE;
            $this->lineBytes = 0;
        } elseif ($length !== null && $length > 0) {
            $this->state = self::FIXED;
            $this->remaining = $length;
        } else {
            $this->state = self::HEAD;
        }
        // no body: the request ends with its head
        $this->pendingEnd = $this->state === self::HEAD;

        return new RequestHead($method, $target, "1.{$minor}", $headers, $chunked, $length);
    }

    private function fixed(): ?string
    {
        if ($this->buffer === '') {
            return null;
        }
        $piece = substr($this->buffer, 0, $this->remaining);
        $this->buffer = substr($this->buffer, strlen($piece));
        $this->remaining -= strlen($piece);
        if ($this->remaining === 0) {
            $this->state = self::HEAD;
            $this->pendingEnd = true;
        }

        return $piece;
    }

    private function chunkSize(): ParseError|false|null
    {
        $end = strpos($this->buffer, "\r\n");
        if ($end === false) {
            if (strlen($this->buffer) > 1024 || str_contains($this->buffer, "\n")) {
                return self::fail(400, 'a malformed chunk size line');
            }

            return null;
        }
        $line = substr($this->buffer, 0, $end);
        $this->buffer = substr($this->buffer, $end + 2);
        $this->lineBytes += $end + 2;
        if ($this->lineBytes > $this->headerBytes) {
            return self::fail(400, 'too many chunks for the bytes they carry');
        }
        // chunk-size [ chunk-ext ]: the extensions are tokens or quoted strings after ';', and are ignored
        if (preg_match('/\A([0-9A-Fa-f]{1,15})((?:[ \t]*;[ \t]*[!#$%&\'*+.^_`|~0-9A-Za-z-]+(?:[ \t]*=[ \t]*(?:[!#$%&\'*+.^_`|~0-9A-Za-z-]+|"(?:[^"\\\\\x00-\x08\x0A-\x1F\x7F]|\\\\.)*"))?)*)\z/', $line, $match) !== 1) {
            return self::fail(400, 'a malformed chunk size');
        }
        $this->remaining = (int) hexdec($match[1]);
        $this->state = $this->remaining === 0 ? self::TRAILERS : self::CHUNK_DATA;

        return false;
    }

    private function chunkData(): ?string
    {
        if ($this->buffer === '') {
            return null;
        }
        $piece = substr($this->buffer, 0, $this->remaining);
        $this->buffer = substr($this->buffer, strlen($piece));
        $this->remaining -= strlen($piece);
        if ($this->remaining === 0) {
            $this->state = self::CHUNK_END;
        }

        return $piece;
    }

    private function chunkEnd(): ParseError|false|null
    {
        if (strlen($this->buffer) < 2) {
            return $this->buffer === '' || $this->buffer === "\r" ? null : self::fail(400, 'a chunk not followed by CRLF');
        }
        if (!str_starts_with($this->buffer, "\r\n")) {
            return self::fail(400, 'a chunk not followed by CRLF');
        }
        $this->buffer = substr($this->buffer, 2);
        $this->state = self::CHUNK_SIZE;

        return false;
    }

    private function trailers(): ParseError|true|null
    {
        if (strlen($this->buffer) < 2) {
            return $this->buffer === '' || $this->buffer === "\r" ? null : self::fail(400, 'trailers are not accepted');
        }
        if (!str_starts_with($this->buffer, "\r\n")) {
            return self::fail(400, 'trailers are not accepted');
        }
        $this->buffer = substr($this->buffer, 2);
        $this->state = self::HEAD;
        $this->paused = true;

        return true;
    }

    private static function fail(int $status, string $reason): ParseError
    {
        return new ParseError($status, $reason);
    }
}
