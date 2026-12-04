<?php

declare(strict_types=1);

namespace Raphp\WebSocket;

use Closure;
use Psr\Log\LoggerInterface;

use function Raphp\Async\async;

use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Async\DeferredFuture;

use function Raphp\Async\delay;

use Raphp\Socket\Socket;
use Raphp\Socket\SocketAddress;
use Raphp\Socket\TlsInfo;
use Raphp\Stream\StreamException;
use Raphp\WebSocket\Internal\Frames;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;

/**
 * One WebSocket connection (RFC 6455): on the server side, or on the client side as its subclass
 * {@see WebSocketConnection} (P10.7): `receive()` gives whole messages, `sendText()` and
 * `sendBinary()` send them, `close()` ends the connection with a code. A peer that stops answering pings is taken as
 * gone; one that sends too much, too fast, or breaks the protocol is closed with the code for it.
 */
class WebSocketClient
{
    /** Messages received but not taken by `receive()`, above which the connection stops reading. */
    private const int QUEUE = 32;

    /** @var \SplQueue<WebSocketMessage> */
    private readonly \SplQueue $messages;

    /** @var ?Suspension<null> a receive() waiting */
    private ?Suspension $receiver = null;

    /** @var ?Suspension<null> the reader, waiting for receive() to take messages */
    private ?Suspension $reader = null;

    private ?WebSocketCloseInfo $closeInfo = null;

    private bool $closing = false;

    /** @var DeferredFuture<null> completes when the connection has closed */
    private readonly DeferredFuture $closed;

    /** @var ?array{int, string, bool} how it will have closed, once our close frame is answered or times out */
    private ?array $pending = null;

    /** @var list<Closure(int, WebSocketCloseInfo): void> */
    private array $onClose = [];

    private int $unansweredPings = 0;

    private readonly string $heartbeat;

    public function __construct(
        private readonly int $id,
        private readonly Socket $socket,
        private readonly WebSocketLimits $limits,
        private readonly LoggerInterface $logger,
        private readonly bool $clientSide = false,
    ) {
        $this->messages = new \SplQueue();
        $this->closed = new DeferredFuture();
        $this->heartbeat = EventLoop::repeat((float) $limits->heartbeatSeconds, $this->ping(...));
        EventLoop::unreference($this->heartbeat);
        async($this->read(...));
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getRemoteAddress(): SocketAddress
    {
        return $this->socket->getRemoteAddress();
    }

    public function getLocalAddress(): SocketAddress
    {
        return $this->socket->getLocalAddress();
    }

    public function getTlsInfo(): ?TlsInfo
    {
        return $this->socket->getTlsInfo();
    }

    /**
     * The next whole message; null once the connection is closed and every message received is taken.
     *
     * @throws CancelledException when the cancellation is requested first
     */
    public function receive(?Cancellation $cancellation = null): ?WebSocketMessage
    {
        while ($this->messages->isEmpty()) {
            if ($this->closeInfo !== null) {
                return null;
            }
            $cancellation?->throwIfRequested();
            /** @var Suspension<null> $suspension */
            $suspension = EventLoop::getSuspension();
            $this->receiver = $suspension;
            $id = $cancellation?->subscribe(function (CancelledException $exception) use ($suspension): void {
                $this->receiver = null;
                $suspension->throw($exception);
            });
            try {
                $suspension->suspend();
            } finally {
                $this->receiver = null;
                if ($cancellation !== null && $id !== null) {
                    $cancellation->unsubscribe($id);
                }
            }
        }
        $message = $this->messages->dequeue();
        $reader = $this->reader;
        $this->reader = null;
        $reader?->resume(null);

        return $message;
    }

    /** @throws WebSocketClosedException when the connection is closed or closing */
    public function sendText(string $data): void
    {
        $this->send(Frames::TEXT, $data);
    }

    /** @throws WebSocketClosedException when the connection is closed or closing */
    public function sendBinary(string $data): void
    {
        $this->send(Frames::BINARY, $data);
    }

    /** Closes with a code and a reason (at most 123 bytes); returns once the peer answered or the close timed out. */
    public function close(int $code = WebSocketCloseCode::NORMAL_CLOSE, string $reason = ''): void
    {
        $this->closeWith($code, $reason, false, fail: false);
        $this->closed->getFuture()->await();
    }

    public function isClosed(): bool
    {
        return $this->closeInfo !== null;
    }

    /** @throws \LogicException before the connection is closed */
    public function getCloseInfo(): WebSocketCloseInfo
    {
        return $this->closeInfo ?? throw new \LogicException('the connection is not closed');
    }

    /** @param Closure(int, WebSocketCloseInfo): void $onClose called with the id and how it closed; at once if it has */
    public function onClose(Closure $onClose): void
    {
        if ($this->closeInfo !== null) {
            $info = $this->closeInfo;
            EventLoop::queue(fn() => $onClose($this->id, $info));

            return;
        }
        $this->onClose[] = $onClose;
    }

    private function send(int $opcode, string $data): void
    {
        if ($this->closing || $this->closeInfo !== null) {
            throw new WebSocketClosedException('the WebSocket connection is closed');
        }
        try {
            $this->socket->write(Frames::encode($opcode, $data, $this->clientSide));
        } catch (StreamException $error) {
            $this->finish(WebSocketCloseCode::ABNORMAL_CLOSE, 'the connection was lost', true);

            throw new WebSocketClosedException('the WebSocket connection is closed', 0, $error);
        }
    }

    /** Reads frames until the connection ends, keeping to the rate limits. */
    private function read(): void
    {
        $frames = new Frames($this->limits->messageBytes, fromClient: !$this->clientSide);
        $message = null; // [binary, data] of a fragmented message in progress
        $window = 0;
        $bytes = 0;
        $count = 0;
        try {
            while ($this->closeInfo === null) {
                $chunk = $this->socket->read();
                if ($chunk === null) {
                    // after our close frame, the end of the connection is as good as the peer's answer
                    $this->pending === null ? $this->finish(WebSocketCloseCode::ABNORMAL_CLOSE, 'the connection was lost', true) : $this->finish(...$this->pending);

                    return;
                }
                $now = (int) floor(hrtime(true) / 1e9);
                if ($now !== $window) {
                    [$window, $bytes, $count] = [$now, 0, 0];
                }
                $bytes += strlen($chunk);
                foreach ($frames->feed($chunk) as $frame) {
                    $this->unansweredPings = 0;
                    if (count($frame) === 2) {
                        [$code, $reason] = $frame;
                        $this->closeWith($code, $reason, false);

                        continue 2; // read on for the peer's answer
                    }
                    ++$count;
                    [$final, $opcode, $payload] = $frame;
                    if ($opcode === Frames::CLOSE) {
                        $this->peerClose($payload);

                        return;
                    }
                    if ($this->closing) {
                        continue; // closing: what else comes is not delivered
                    }
                    if ($opcode === Frames::PING) {
                        $this->control(Frames::PONG, $payload);

                        continue;
                    }
                    if ($opcode === Frames::PONG) {
                        continue;
                    }
                    if ($opcode === Frames::CONTINUATION) {
                        if ($message === null) {
                            $this->closeWith(WebSocketCloseCode::PROTOCOL_ERROR, 'a continuation with no message to continue', false);

                            continue 2;
                        }
                        $message[1] .= $payload;
                    } else {
                        if ($message !== null) {
                            $this->closeWith(WebSocketCloseCode::PROTOCOL_ERROR, 'a new message before the last one ended', false);

                            continue 2;
                        }
                        $message = [$opcode === Frames::BINARY, $payload];
                    }
                    if (strlen($message[1]) > $this->limits->messageBytes) {
                        $this->closeWith(WebSocketCloseCode::MESSAGE_TOO_LARGE, "a message over the limit of {$this->limits->messageBytes} bytes", false);
                        $message = null;

                        continue 2;
                    }
                    if (!$final) {
                        continue;
                    }
                    [$binary, $data] = $message;
                    $message = null;
                    if (!$binary && !mb_check_encoding($data, 'UTF-8')) {
                        $this->closeWith(WebSocketCloseCode::INCONSISTENT_FRAME_DATA_TYPE, 'a text message that is not UTF-8', false);

                        continue 2;
                    }
                    $this->deliver(new WebSocketMessage($data, $binary));
                }
                if ($bytes > $this->limits->bytesPerSecond || $count > $this->limits->framesPerSecond) {
                    delay(max(0.0, ($window + 1) - hrtime(true) / 1e9)); // over the rate: wait for the next second
                }
            }
        } catch (StreamException) {
            $this->finish(WebSocketCloseCode::ABNORMAL_CLOSE, 'the connection was lost', true);
        }
    }

    private function deliver(WebSocketMessage $message): void
    {
        $this->messages->enqueue($message);
        $receiver = $this->receiver;
        $this->receiver = null;
        $receiver?->resume(null);
        while ($this->messages->count() >= self::QUEUE && $this->closeInfo === null) {
            /** @var Suspension<null> $reader */
            $reader = EventLoop::getSuspension();
            $this->reader = $reader;
            $reader->suspend(); // the handler is behind: stop reading until it catches up
        }
    }

    /** The peer's close frame: answered with the same code, then the connection ends. */
    private function peerClose(string $payload): void
    {
        $code = WebSocketCloseCode::NONE;
        $reason = '';
        if (strlen($payload) === 1) {
            $this->answerClose(WebSocketCloseCode::PROTOCOL_ERROR, 'a close frame of one byte', false);

            return;
        }
        if (strlen($payload) >= 2) {
            $code = (ord($payload[0]) << 8) | ord($payload[1]);
            $reason = substr($payload, 2);
            if (!self::validCode($code) || !mb_check_encoding($reason, 'UTF-8')) {
                $this->answerClose(WebSocketCloseCode::PROTOCOL_ERROR, 'a close frame with an invalid code or reason', false);

                return;
            }
        }
        if ($this->pending !== null) {
            $this->finish(...$this->pending); // the answer to our close

            return;
        }
        $this->answerClose($code, $reason, true);
    }

    /** Answers the peer's close frame and ends the connection. */
    private function answerClose(int $code, string $reason, bool $byPeer): void
    {
        $this->closing = true;
        $this->control(Frames::CLOSE, $code === WebSocketCloseCode::NONE ? '' : pack('n', $code));
        $this->finish($code, $reason, $byPeer);
    }

    /**
     * Sends a close frame; the connection ends on the peer's answer, the end of the connection, or `closeSeconds`.
     * When this side `fail`s the connection (a protocol error, a limit), a server ends it as soon as the frame is
     * written, as RFC 6455 7.1.7 prefers; a client still leaves the TCP close to the server (7.1.1).
     */
    private function closeWith(int $code, string $reason, bool $byPeer, bool $fail = true): void
    {
        if ($this->closing || $this->closeInfo !== null) {
            return;
        }
        $this->closing = true;
        $reason = mb_strcut($reason, 0, 123, 'UTF-8');
        $this->pending = [$code, $reason, $byPeer];
        // the reader finishes on the peer's answer or the end of the connection; this, if neither comes in time. It is
        // set first: a peer that does not read may never take the close frame, and then the write waits for ever.
        EventLoop::unreference(EventLoop::delay($this->limits->closeSeconds, fn() => $this->finish($code, $reason, $byPeer)));
        async(function () use ($code, $reason, $byPeer, $fail): void {
            $this->control(Frames::CLOSE, pack('n', $code) . $reason);
            if ($fail && !$this->clientSide) {
                $this->finish($code, $reason, $byPeer);
            }
        });
    }

    private function control(int $opcode, string $payload): void
    {
        try {
            $this->socket->write(Frames::encode($opcode, $payload, $this->clientSide));
        } catch (StreamException) {
            // the connection is gone; finish() records it
        }
    }

    private function ping(): void
    {
        if ($this->closing || $this->closeInfo !== null) {
            return;
        }
        if ($this->unansweredPings >= $this->limits->missedPings) {
            $this->closeWith(WebSocketCloseCode::POLICY_VIOLATION, 'the client did not answer pings', false);

            return;
        }
        ++$this->unansweredPings;
        async(fn() => $this->control(Frames::PING, (string) $this->unansweredPings));
    }

    private function finish(int $code, string $reason, bool $byPeer): void
    {
        if ($this->closeInfo !== null) {
            return;
        }
        $this->closeInfo = $info = new WebSocketCloseInfo($code, $reason, $byPeer);
        EventLoop::cancel($this->heartbeat);
        $this->socket->close();
        if (!$this->closed->isComplete()) {
            $this->closed->complete();
        }
        foreach ([$this->receiver, $this->reader] as $waiting) {
            $waiting?->resume(null);
        }
        $this->receiver = null;
        $this->reader = null;
        foreach ($this->onClose as $callback) {
            try {
                $callback($this->id, $info);
            } catch (\Throwable $error) {
                $this->logger->error('a WebSocket close callback failed: ' . $error->getMessage(), ['exception' => $error]);
            }
        }
        $this->onClose = [];
    }

    private static function validCode(int $code): bool
    {
        return ($code >= 1000 && $code <= 1003) || ($code >= 1007 && $code <= 1011) || ($code >= 3000 && $code <= 4999);
    }
}
