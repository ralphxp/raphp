<?php

declare(strict_types=1);

namespace Raphp\Http\Client\Internal;

use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Async\CompositeCancellation;
use Raphp\Async\TimeoutCancellation;
use Raphp\Http\Client\ParseException;
use Raphp\Http\Client\Request;
use Raphp\Http\Client\Response;
use Raphp\Http\Client\ResponseBody;
use Raphp\Http\Client\TimeoutException;
use Raphp\Http\ClientLimits;
use Raphp\Socket\Socket;
use Raphp\Stream\ReadableStream;
use Raphp\Stream\StreamException;

/**
 * One HTTP/1.1 connection of the client (plan P10.9): sends a request, reads the answer's head, then gives the body
 * as it comes (by length, in chunks, or to the end of the connection). One exchange at a time; back to the pool when
 * a body has been read to its end on a connection that may be kept.
 *
 * @internal
 */
final class Http1Connection
{
    private const int LINE_BYTES = 4096;

    /** Taken from the pool's idle connections rather than made for this request. */
    public bool $reused = false;

    /** The pool's timer that closes it while idle. */
    public ?string $idleTimer = null;

    private string $buffer = '';

    private bool $keep = true;

    public function __construct(public readonly string $key, private readonly Socket $socket, private readonly ConnectionPool $pool) {}

    public function isClosed(): bool
    {
        return $this->socket->isClosed();
    }

    public function close(): void
    {
        $this->socket->close();
    }

    /**
     * @param Cancellation $until the caller's cancellation and the transfer deadline
     *
     * @throws NoResponse when the connection ended before any byte of an answer
     * @throws TimeoutException|ParseException|StreamException
     * @throws CancelledException when `$until` comes first
     */
    public function send(Request $request, ClientLimits $limits, Cancellation $until): Response
    {
        try {
            $this->write($request, $until);
            $head = $this->head($request, $limits, $until);
        } catch (\Throwable $error) {
            $this->close();

            throw $error;
        }
        [$version, $status, $reason, $headers] = $head;
        [$mode, $length] = $this->framing($request->getMethod(), $version, $status, $headers);
        $state = new BodyState($mode, $length, $mode === 'length' && $length > $limits->responseBytes);
        if ($mode === 'none' || ($mode === 'length' && $length === 0)) {
            $state->done = true;
            $this->finished();
        }
        $body = new ResponseBody(
            function (?Cancellation $cancellation) use ($state, $limits, $until): ?string {
                if ($state->done) {
                    return null;
                }
                $deadline = $cancellation === null ? $until : new CompositeCancellation($until, $cancellation);
                try {
                    if ($state->tooLarge) {
                        throw new ParseException("the response body size exceeded the limit of {$limits->responseBytes} bytes (content-length {$state->remaining})");
                    }
                    $piece = $this->piece($state, $limits, $deadline);
                } catch (ParseException|TimeoutException $error) {
                    $state->done = true;
                    $this->close();

                    throw new StreamException($error->getMessage(), 0, $error);
                } catch (\Throwable $error) {
                    $state->done = true;
                    $this->close();

                    throw $error;
                }
                if ($piece === null) {
                    $state->done = true;
                    $this->finished();

                    return null;
                }
                $state->received += strlen($piece);
                if ($state->received > $limits->responseBytes) {
                    $state->done = true;
                    $this->close();
                    $error = new ParseException("the response body size exceeded the limit of {$limits->responseBytes} bytes");

                    throw new StreamException($error->getMessage(), 0, $error);
                }

                return $piece;
            },
            function () use ($state): void {
                if (!$state->done) {
                    $state->done = true;
                    $this->close(); // dropped before its end: the rest would be in the way of the next answer
                }
            },
        );

        return new Response($version, $status, $reason, $headers, $body, $request);
    }

    private function write(Request $request, Cancellation $until): void
    {
        $uri = $request->getUri();
        $target = ($uri->getPath() === '' ? '/' : $uri->getPath()) . ($uri->getQuery() === '' ? '' : '?' . $uri->getQuery());
        $head = "{$request->getMethod()} {$target} HTTP/1.1\r\n";
        $headers = $request->getHeaders();
        $headers['host'] ??= [$uri->getHost() . ($uri->getPort() === null ? '' : ':' . $uri->getPort())];
        $headers['user-agent'] ??= ['Raphp'];
        $headers['accept'] ??= ['*/*'];
        unset($headers['content-length'], $headers['transfer-encoding'], $headers['connection']);
        $body = $request->getBody();
        if ($body instanceof ReadableStream) {
            $headers['transfer-encoding'] = ['chunked'];
        } elseif ($body !== '' || in_array($request->getMethod(), ['POST', 'PUT', 'PATCH'], true)) {
            $headers['content-length'] = [(string) strlen($body)];
        }
        foreach ($headers as $name => $values) {
            foreach ($values as $value) {
                $head .= "{$name}: {$value}\r\n";
            }
        }
        // a cancellation during a write ends it by closing the connection
        $id = $until->subscribe(fn() => $this->socket->close());
        try {
            if (is_string($body)) {
                $this->socket->write($head . "\r\n" . $body);

                return;
            }
            $this->socket->write($head . "\r\n");
            while (($chunk = $body->read($until)) !== null) {
                if ($chunk !== '') {
                    $this->socket->write(dechex(strlen($chunk)) . "\r\n{$chunk}\r\n");
                }
            }
            $this->socket->write("0\r\n\r\n");
        } catch (StreamException $error) {
            $until->throwIfRequested();

            throw new NoResponse('the connection broke while the request was sent: ' . $error->getMessage(), true, $error);
        } finally {
            $until->unsubscribe($id);
        }
    }

    /**
     * The answer's head, past any 1xx.
     *
     * @return array{string, int, string, array<string, list<string>>}
     */
    private function head(Request $request, ClientLimits $limits, Cancellation $until): array
    {
        $any = false;
        while (true) {
            while (true) {
                $end = strpos($this->buffer, "\r\n\r\n");
                if ($end !== false) {
                    break;
                }
                if (strlen($this->buffer) > $limits->headerBytes) {
                    throw new ParseException("the response headers are over {$limits->headerBytes} bytes");
                }
                if (!$this->fill($limits, $until)) {
                    if (!$any && $this->buffer === '') {
                        throw new NoResponse('the server closed the connection without answering', false);
                    }

                    throw new ParseException('the server closed the connection in the middle of the response headers');
                }
                $any = true;
            }
            if ($end > $limits->headerBytes) {
                throw new ParseException("the response headers are over {$limits->headerBytes} bytes");
            }
            $lines = explode("\r\n", substr($this->buffer, 0, $end));
            $this->buffer = substr($this->buffer, $end + 4);
            if (preg_match('#\AHTTP/(1\.[01]) ([1-9]\d\d)(?: ([^\x00-\x08\x0A-\x1F\x7F]*))?\z#', array_shift($lines), $status) !== 1) {
                throw new ParseException('the answer is not HTTP/1.x');
            }
            $headers = [];
            foreach ($lines as $line) {
                if (preg_match('/\A([!#$%&\'*+.^_`|~0-9A-Za-z-]+):[ \t]*([^\x00-\x08\x0A-\x1F\x7F]*?)[ \t]*\z/', $line, $header) !== 1) {
                    throw new ParseException('a response header is not valid');
                }
                $headers[strtolower($header[1])][] = $header[2];
            }
            $code = (int) $status[2];
            if ($code === 101) {
                throw new ParseException('the server switched protocols, which this client did not ask for');
            }
            if ($code >= 200) {
                return [$status[1], $code, $status[3] ?? '', $headers];
            }
            // 1xx: an interim answer, the real one follows
        }
    }

    /**
     * How the body is framed: none, a length, chunks, or until the connection ends.
     *
     * @param array<string, list<string>> $headers
     *
     * @return array{string, int}
     */
    private function framing(string $method, string $version, int $status, array $headers): array
    {
        $connection = array_map('trim', explode(',', strtolower(implode(',', $headers['connection'] ?? []))));
        $this->keep = $version === '1.1' ? !in_array('close', $connection, true) : in_array('keep-alive', $connection, true);
        if ($method === 'HEAD' || $status === 204 || $status === 304) {
            return ['none', 0];
        }
        if (isset($headers['transfer-encoding'])) {
            $codings = array_map('trim', explode(',', strtolower(implode(',', $headers['transfer-encoding']))));
            if (end($codings) === 'chunked') {
                return ['chunked', 0];
            }
            $this->keep = false;

            return ['close', 0];
        }
        if (isset($headers['content-length'])) {
            $lengths = array_unique(array_map('trim', explode(',', implode(',', $headers['content-length']))));
            if (count($lengths) !== 1 || preg_match('/\A\d{1,18}\z/', $lengths[0]) !== 1) {
                throw new ParseException('the content-length is not valid');
            }

            return ['length', (int) $lengths[0]];
        }
        $this->keep = false;

        return ['close', 0];
    }

    /** The next piece of the body, null at its end. */
    private function piece(BodyState $state, ClientLimits $limits, Cancellation $until): ?string
    {
        while (true) {
            switch ($state->mode) {
                case 'length':
                    if ($state->remaining === 0) {
                        return null;
                    }
                    if ($this->buffer === '' && !$this->fill($limits, $until)) {
                        throw new ParseException("the connection ended {$state->remaining} bytes before the end of the body");
                    }
                    $piece = substr($this->buffer, 0, $state->remaining);
                    $this->buffer = substr($this->buffer, strlen($piece));
                    $state->remaining -= strlen($piece);

                    return $piece;
                case 'close':
                    if ($this->buffer === '' && !$this->fill($limits, $until)) {
                        return null;
                    }
                    [$piece, $this->buffer] = [$this->buffer, ''];

                    return $piece;
                default: // chunked
                    if ($state->chunk > 0) {
                        if ($this->buffer === '' && !$this->fill($limits, $until)) {
                            throw new ParseException('the connection ended in the middle of a chunk');
                        }
                        $piece = substr($this->buffer, 0, $state->chunk);
                        $this->buffer = substr($this->buffer, strlen($piece));
                        $state->chunk -= strlen($piece);
                        if ($state->chunk === 0) {
                            $state->chunk = -1;
                        }

                        return $piece;
                    }
                    $line = $this->line($limits, $until);
                    if ($state->chunk === -1) {
                        if ($line !== '') {
                            throw new ParseException('a chunk is longer than its size says');
                        }
                        $state->chunk = 0;

                        continue 2;
                    }
                    if (preg_match('/\A([0-9A-Fa-f]{1,15})[ \t]*(?:;.*)?\z/', $line, $size) !== 1) {
                        throw new ParseException('a chunk size is not valid');
                    }
                    $state->chunk = (int) hexdec($size[1]);
                    if ($state->chunk === 0) {
                        $trailers = 0;
                        while (($trailer = $this->line($limits, $until)) !== '') {
                            $trailers += strlen($trailer);
                            if ($trailers > $limits->headerBytes) {
                                throw new ParseException("the trailers are over {$limits->headerBytes} bytes");
                            }
                        }

                        return null;
                    }
            }
        }
    }

    private function line(ClientLimits $limits, Cancellation $until): string
    {
        while (true) {
            $end = strpos($this->buffer, "\r\n");
            if ($end !== false) {
                break;
            }
            if (strlen($this->buffer) > self::LINE_BYTES) {
                throw new ParseException('a chunk line is too long');
            }
            if (!$this->fill($limits, $until)) {
                throw new ParseException('the connection ended in the middle of the chunks');
            }
        }
        $line = substr($this->buffer, 0, $end);
        $this->buffer = substr($this->buffer, $end + 2);

        return $line;
    }

    /** Reads more into the buffer; false when the connection has ended. */
    private function fill(ClientLimits $limits, Cancellation $until): bool
    {
        try {
            $chunk = $this->socket->read(new CompositeCancellation($until, new TimeoutCancellation($limits->inactivityTimeout)));
        } catch (CancelledException $cancelled) {
            $until->throwIfRequested();

            throw new TimeoutException("nothing came from the server for {$limits->inactivityTimeout} s (the inactivity timeout)", 0, $cancelled);
        }
        if ($chunk === null) {
            return false;
        }
        $this->buffer .= $chunk;

        return true;
    }

    /** The exchange is over: kept for the next request, or closed. */
    private function finished(): void
    {
        if ($this->keep && $this->buffer === '' && !$this->socket->isClosed()) {
            $this->pool->release($this);
        } else {
            $this->close();
        }
    }
}
