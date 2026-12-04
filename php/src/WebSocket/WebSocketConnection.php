<?php

declare(strict_types=1);

namespace Raphp\WebSocket;

use Psr\Log\LoggerInterface;
use Raphp\Socket\Socket;

/**
 * A WebSocket connection this process opened ({@see WebSocketConnector}, plan P10.7): the same as the server side's,
 * with its frames masked as a client's must be, and the headers of the server's handshake answer.
 */
final class WebSocketConnection extends WebSocketClient
{
    /** @param array<string, list<string>> $responseHeaders lowercase name => values */
    public function __construct(int $id, Socket $socket, WebSocketLimits $limits, LoggerInterface $logger, private readonly array $responseHeaders)
    {
        parent::__construct($id, $socket, $limits, $logger, clientSide: true);
    }

    /** A header of the server's handshake answer; null when it sent none. */
    public function getResponseHeader(string $name): ?string
    {
        return $this->responseHeaders[strtolower($name)][0] ?? null;
    }
}
