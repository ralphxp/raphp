<?php

declare(strict_types=1);

namespace Raphp\Http\Server\Internal;

use Closure;
use Psr\Log\LoggerInterface;

use function Raphp\Async\async;

use Raphp\Async\CancelledException;
use Raphp\Async\DeferredCancellation;
use Raphp\Async\TimeoutCancellation;
use Raphp\Http\Server\Client;
use Raphp\Http\Server\ClientException;
use Raphp\Http\Server\Http1\ParseError;
use Raphp\Http\Server\Http1\Parser;
use Raphp\Http\Server\Http1\RequestHead;
use Raphp\Http\Server\Http1\Writer;
use Raphp\Http\Server\Http2\Http2Connection;
use Raphp\Http\Server\HttpErrorException;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestBody;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;
use Raphp\Http\Uri;
use Raphp\Socket\Socket;
use Raphp\Stream\ReadableBuffer;
use Raphp\Stream\StreamException;
use Revolt\EventLoop;

/**
 * One HTTP/1.1 connection: requests read in turn, each answered before the next is read (pipelined ones too).
 *
 * Timeouts: between requests the connection may stay idle `connectionTimeout` seconds; once a request's head has
 * started it must be complete within `streamTimeout` seconds, and so must each piece of its body and each write of the
 * answer, so a client that sends or reads slowly cannot hold the connection.
 *
 * @internal
 */
final class Http1Connection
{
    private readonly Parser $parser;

    /** @var list<RequestHead|string|true|ParseError> events not handled yet */
    private array $events = [];

    private ?Client $client = null;

    /** Set while a request is in progress, so a server stop waits for it. */
    private bool $busy = false;

    /** The socket was given to an upgrade handler: it is not closed here. */
    private bool $handedOver = false;

    private bool $stopping = false;

    /** Cancelled when a read's deadline passes; the connection ends with it, so one is enough. */
    private readonly DeferredCancellation $expired;

    /** hrtime (ns) by which the read or write in progress must be done; null when none is. */
    private ?int $deadline = null;

    /** Whether the deadline is a write's (the socket is then closed) or a read's (the read is cancelled). */
    private bool $writing = false;

    private ?string $timer = null;

    /** Whether no request has come yet: only the first bytes may be the HTTP/2 preface. */
    private bool $first = true;

    /** The HTTP/2 connection this one became (P10.6). */
    private ?Http2Connection $http2 = null;

    /** hrtime (ns) at which the timer fires. */
    private int $timerDue = 0;

    /**
     * @param Closure(int, ?string): Response $errorPage
     * @param Closure(): void $acquire waits for a free request slot (the concurrency limit)
     * @param Closure(): void $release
     */
    public function __construct(
        private readonly int $id,
        private readonly Socket $socket,
        private readonly bool $tls,
        private readonly RequestHandler $handler,
        private readonly Closure $errorPage,
        private readonly LoggerInterface $logger,
        private readonly int $headerBytes,
        private readonly int $bodyBytes,
        private readonly float $streamTimeout,
        private readonly float $connectionTimeout,
        private readonly Closure $acquire,
        private readonly Closure $release,
    ) {
        $this->parser = new Parser($headerBytes);
        $this->expired = new DeferredCancellation();
    }

    public function run(): void
    {
        try {
            if ($this->tls) {
                $this->socket->setupTls(new TimeoutCancellation($this->streamTimeout));
            }
            $this->client = new Client($this->id, $this->socket->getRemoteAddress(), $this->socket->getLocalAddress(), $this->socket->getTlsInfo());
            if ($this->socket->getTlsInfo()?->getApplicationLayerProtocol() === 'h2') {
                $this->http2('');

                return;
            }
            while (!$this->stopping || $this->first) { // when stopping, a connection still gets its first request
                $head = $this->nextHead();
                if ($head === null) {
                    return;
                }
                if (is_string($head)) {
                    $this->http2($head); // prior knowledge: a client in the clear that starts with the HTTP/2 preface

                    return;
                }
                if ($head instanceof ParseError) {
                    $this->answerError($head->status, $head->reason);

                    return;
                }
                if (!$this->serve($head)) {
                    return;
                }
            }
        } catch (CancelledException|StreamException) {
            // a timeout, a failed TLS handshake, or the client went away: nothing to answer
        } catch (\Throwable $error) {
            $this->logger->error('HTTP connection failed: ' . $error->getMessage(), ['exception' => $error]);
        } finally {
            if ($this->timer !== null) {
                EventLoop::cancel($this->timer);
            }
            if (!$this->handedOver) {
                $this->socket->close();
            }
        }
    }

    /**
     * Sets the deadline of the read or write about to happen. One timer serves the connection: it is set again only
     * when it fires before the deadline, so a request costs no timer of its own.
     */
    private function until(float $seconds, bool $writing = false): void
    {
        $this->deadline = hrtime(true) + (int) ($seconds * 1e9);
        $this->writing = $writing;
        if ($this->timer !== null && $this->timerDue <= $this->deadline) {
            return; // it fires in time, and checks again then
        }
        if ($this->timer !== null) {
            EventLoop::cancel($this->timer); // set for a later deadline: brought forward
        }
        $this->timerDue = $this->deadline;
        $this->timer = EventLoop::delay($seconds, $this->check(...));
    }

    private function check(): void
    {
        $this->timer = null;
        if ($this->deadline === null) {
            return;
        }
        $left = $this->deadline - hrtime(true);
        if ($left > 0) {
            $this->timerDue = $this->deadline;
            $this->timer = EventLoop::delay($left / 1e9, $this->check(...));

            return;
        }
        $this->deadline = null;
        if ($this->writing) {
            $this->socket->close(); // a client that does not take the bytes: cut off
        } else {
            $this->expired->cancel();
        }
    }

    /**
     * Closes the connection when it waits for a request; one in progress is answered first, and so is the first
     * request of a connection that has sent none yet (F136: its client sent it, or is sending it). `$now`: closes
     * whatever it waits for.
     */
    public function stop(bool $now = false): void
    {
        if ($this->http2 !== null) {
            $this->http2->stop();

            return;
        }
        $this->stopping = true;
        if (!$this->busy && !$this->handedOver && (!$this->first || $now)) {
            $this->socket->close();
        }
    }

    public function isBusy(): bool
    {
        return $this->http2?->isBusy() ?? $this->busy;
    }

    /** Whether no request has come on it yet: a stop waits a moment for its first (F136). */
    public function isFresh(): bool
    {
        return $this->first;
    }

    /** Serves the rest of the connection as HTTP/2; `$read` holds the bytes already read. */
    private function http2(string $read): void
    {
        assert($this->client !== null);
        $this->deadline = null;
        $this->http2 = new Http2Connection($this->socket, $this->client, $this->tls, $this->handler, $this->errorPage, $this->logger, $this->headerBytes, $this->bodyBytes, $this->streamTimeout, $this->connectionTimeout, $this->acquire, $this->release);
        $this->http2->run($read);
    }

    /**
     * The next request's head, or a refusal; null when the client closed or stayed idle too long; the bytes read when
     * a connection in the clear starts with the HTTP/2 preface.
     */
    private function nextHead(): RequestHead|ParseError|string|null
    {
        $started = false;
        if ($this->events === []) {
            $this->until($this->connectionTimeout); // idle until the first byte of a request
        }
        while ($this->events === []) {
            try {
                $bytes = $this->socket->read($this->expired->getCancellation());
            } catch (CancelledException) {
                return $started ? new ParseError(408, 'the request head took too long') : null;
            }
            if ($bytes === null) {
                return null;
            }
            if ($this->first && !$this->tls && str_starts_with(Http2Connection::PREFACE, substr($bytes, 0, min(strlen($bytes), 24))) && str_starts_with($bytes, 'PRI ')) {
                return $bytes;
            }
            if (!$started) {
                $started = true;
                $this->until($this->streamTimeout); // then the whole head within the stream timeout
            }
            $this->events = $this->parser->feed($bytes);
        }
        $this->deadline = null;
        $this->first = false;
        $event = array_shift($this->events);
        if ($event instanceof RequestHead || $event instanceof ParseError) {
            return $event;
        }

        return new ParseError(400, 'a request that did not start with its head'); // cannot happen: the parser starts with one
    }

    /** Answers one request; false when the connection is to close. */
    private function serve(RequestHead $head): bool
    {
        assert($this->client !== null);
        $this->busy = true;
        try {
            $request = $this->request($head);
            if ($request instanceof ParseError) {
                $this->answerError($request->status, $request->reason);

                return false;
            }
            $expect = strtolower($request->getHeader('expect') ?? '');
            if ($expect !== '' && $expect !== '100-continue') {
                $this->answerError(417, 'only "Expect: 100-continue" is understood');

                return false;
            }
            if (($head->contentLength ?? 0) > $this->bodyBytes) {
                $this->answerError(413, "the request body is over its limit of {$this->bodyBytes} bytes");

                return false;
            }

            $body = null;
            $pump = null;
            if ($head->hasBody()) {
                $continue = $expect === '100-continue' && $head->version === '1.1'
                    ? fn() => $this->write("HTTP/1.1 100 Continue\r\n\r\n")
                    : null;
                $body = new BodyQueue($this->client, $this->bodyBytes, $continue);
                $request->setBody(new RequestBody($body, $body->raiseLimit(...)));
                $pump = async(fn(): bool => $this->pump($body));
            } else {
                $this->expectEnd();
            }
            $response = $this->respond($request);
            $keepAlive = $this->keepAlive($request, $response) && !$this->stopping;
            $complete = $body === null || $body->isComplete();
            if (!$complete) {
                $keepAlive = false; // the handler answered before the whole body came: the rest is not read
                $body->close();
            }
            $keepAlive = $this->send($request, $response, $keepAlive) && $keepAlive;
            if (!$complete) {
                return false; // closing the connection ends the pump
            }
            if ($pump !== null && !$pump->await()) {
                return false;
            }
            if (!$keepAlive) {
                return false;
            }
            $this->events = [...$this->events, ...$this->parser->next()];

            return true;
        } finally {
            $this->busy = false;
        }
    }

    private function request(RequestHead $head): Request|ParseError
    {
        assert($this->client !== null);
        $hosts = [];
        foreach ($head->headers as [$name, $value]) {
            if (strcasecmp($name, 'host') === 0) {
                $hosts[] = $value;
            }
        }
        if (count($hosts) > 1 || ($hosts === [] && $head->version === '1.1')) {
            return new ParseError(400, 'a request needs exactly one Host header');
        }
        $host = $hosts[0] ?? (string) $this->socket->getLocalAddress();
        $scheme = $this->tls ? 'https' : 'http';
        try {
            if (str_starts_with($head->target, '/')) {
                $uri = RequestUri::fromTarget($scheme, $host, $head->target) ?? throw new \InvalidArgumentException('not a valid Host');
            } elseif ($head->target === '*' && $head->method === 'OPTIONS') {
                $uri = Uri::parse("{$scheme}://{$host}");
            } elseif (preg_match('#\Ahttps?://#i', $head->target) === 1) {
                $uri = Uri::parse($head->target);
            } else {
                return new ParseError(400, 'a request target the server does not take');
            }
            if ($uri->getHost() === '') {
                return new ParseError(400, 'a request without a host');
            }
            $headers = [];
            foreach ($head->headers as [$name, $value]) {
                $headers[strtolower($name)][] = $value;
            }
            $request = new Request($this->client, $head->method, $uri, [], '', $head->version);
            $request->setCheckedHeaders($headers); // the parser checked every name and value

            return $request;
        } catch (\Throwable) {
            return new ParseError(400, 'a malformed request target or Host header');
        }
    }

    /** The `true` that ends a request without a body. */
    private function expectEnd(): void
    {
        if (($this->events[0] ?? null) === true) {
            array_shift($this->events);
        }
    }

    /** Feeds the body to the handler as it arrives; false when the connection is to close (the body failed). */
    private function pump(BodyQueue $body): bool
    {
        while (true) {
            while ($this->events !== []) {
                $event = array_shift($this->events);
                if ($event === true) {
                    $body->end();

                    return true;
                }
                if ($event instanceof ParseError) {
                    assert($this->client !== null);
                    $body->fail(new ClientException($this->client, $event->reason, $event->status));

                    return false;
                }
                if (is_string($event) && !$body->push($event)) {
                    return false;
                }
            }
            $this->until($this->streamTimeout);
            try {
                $bytes = $this->socket->read($this->expired->getCancellation());
                $this->deadline = null;
            } catch (CancelledException) {
                assert($this->client !== null);
                $body->fail(new ClientException($this->client, 'the request body took too long', 408));

                return false;
            } catch (StreamException $error) {
                assert($this->client !== null);
                $body->fail(new ClientException($this->client, 'the client went away during the request body', 400, $error));

                return false;
            }
            if ($bytes === null) {
                assert($this->client !== null);
                $body->fail(new ClientException($this->client, 'the client went away during the request body', 400));

                return false;
            }
            $this->events = $this->parser->feed($bytes);
        }
    }

    private function respond(Request $request): Response
    {
        ($this->acquire)();
        try {
            return $this->handler->handleRequest($request);
        } catch (HttpErrorException $error) {
            return ($this->errorPage)($error->getStatus(), $error->getReason());
        } catch (ClientException $error) {
            return ($this->errorPage)($error->getStatus(), null);
        } catch (\Throwable $error) {
            $this->logger->error('a request handler failed: ' . $error->getMessage(), ['exception' => $error]);

            return ($this->errorPage)(500, null);
        } finally {
            ($this->release)();
        }
    }

    private function keepAlive(Request $request, Response $response): bool
    {
        $tokens = static fn(?string $value): array => array_map('trim', explode(',', strtolower($value ?? '')));
        $asked = $tokens($request->getHeader('connection'));
        if (in_array('close', $asked, true) || in_array('close', $tokens($response->getHeader('connection')), true)) {
            return false;
        }

        return $request->getProtocolVersion() === '1.1' || in_array('keep-alive', $asked, true);
    }

    /** Writes the response; false when the connection cannot go on (written until close, or the client went away). */
    private function send(Request $request, Response $response, bool $keepAlive): bool
    {
        $version = $request->getProtocolVersion();
        $date = Writer::date(time());
        $upgrade = $response->getUpgradeHandler();
        if ($upgrade !== null && $response->getStatus() === 101) {
            $this->write(Writer::head($response, $version, null, false, true, $date));
            $this->handedOver = true;
            $socket = new UpgradedSocket($this->socket, $this->parser->rest());
            async(function () use ($upgrade, $socket, $request, $response): void {
                try {
                    $upgrade($socket, $request, $response);
                } catch (\Throwable $error) {
                    $this->logger->error('an upgrade handler failed: ' . $error->getMessage(), ['exception' => $error]);
                    $socket->close();
                }
            });

            return false;
        }

        $body = $response->getBody();
        if ($request->getMethod() === 'HEAD' || !Writer::mayHaveBody($response->getStatus())) {
            $body->close();
            $this->write(Writer::head($response, $version, $request->getMethod() === 'HEAD' ? null : 0, false, $keepAlive, $date));

            return $keepAlive;
        }
        // A string body gets a length. A stream is sent in chunks as it comes, its first piece at once: waiting for a
        // second piece to see whether it ends would hold back the first event of a stream that waits between its
        // pieces (F120). Only a stream that is empty gets a length (0).
        $first = [];
        try {
            $wanted = $body instanceof ReadableBuffer ? 2 : 1;
            while (count($first) < $wanted && ($chunk = self::chunk($body)) !== null) {
                $first[] = $chunk;
            }
        } catch (\Throwable $error) {
            $this->logger->error('a response body failed before it was sent: ' . $error->getMessage(), ['exception' => $error]);
            $this->answerError(500, null);

            return false;
        }
        if (count($first) < $wanted) {
            $whole = implode('', $first);
            $this->write(Writer::head($response, $version, strlen($whole), false, $keepAlive, $date) . $whole);

            return $keepAlive;
        }
        $chunked = $version === '1.1';
        $keepAlive = $keepAlive && $chunked; // HTTP/1.0 without a length: the end of the connection ends the body
        $start = implode('', $first);
        $this->write(Writer::head($response, $version, null, $chunked, $keepAlive, $date) . ($chunked ? Writer::chunk($start) : $start));
        try {
            while (($chunk = self::chunk($body)) !== null) {
                $this->write($chunked ? Writer::chunk($chunk) : $chunk);
            }
        } catch (StreamException $error) {
            throw $error; // the client went away
        } catch (\Throwable $error) {
            // the head is sent: the only way to say the body failed is to end the connection without its end
            $this->logger->error('a response body failed while it was sent: ' . $error->getMessage(), ['exception' => $error]);

            return false;
        }
        if ($chunked) {
            $this->write(Writer::lastChunk());
        }

        return $keepAlive;
    }

    /**
     * The body's next chunk: a stream gives another one at each call.
     *
     * @phpstan-impure
     */
    private static function chunk(\Raphp\Stream\ReadableStream $body): ?string
    {
        return $body->read();
    }

    /** Answers with an error page and closes the connection. */
    private function answerError(int $status, ?string $reason): void
    {
        try {
            $response = ($this->errorPage)($status, $reason);
            $body = \Raphp\Stream\buffer($response->getBody());
            $this->write(Writer::head($response, '1.1', strlen($body), false, false, Writer::date(time())) . $body);
            $this->socket->end();
        } catch (StreamException) {
        }
    }

    /** Writes, closing the connection when the client does not take the bytes within the stream timeout. */
    private function write(string $bytes): void
    {
        $this->until($this->streamTimeout, writing: true);
        try {
            $this->socket->write($bytes);
        } finally {
            $this->deadline = null;
        }
    }
}
