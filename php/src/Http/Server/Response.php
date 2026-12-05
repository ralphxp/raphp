<?php

declare(strict_types=1);

namespace Raphp\Http\Server;

use Closure;
use Raphp\Http\Cookie\ResponseCookie;
use Raphp\Socket\Socket;
use Raphp\Stream\ReadableBuffer;
use Raphp\Stream\ReadableStream;

/**
 * A response: status, headers, cookies, and a body given whole or as a stream. A handler that takes the connection
 * over (WebSocket) calls `upgrade()`: once the 101 is sent, the server gives it the socket.
 */
final class Response extends Message
{
    private string $reason;

    private ReadableStream $body;

    /** @var array<string, ResponseCookie> */
    private array $cookies = [];

    /** @var ?Closure(Socket, Request, Response): void */
    private ?Closure $upgrade = null;

    /**
     * @param array<string, string|list<string>> $headers
     *
     * @throws \InvalidArgumentException when the status is not 100 to 599 or a header is not valid
     */
    public function __construct(private int $status = 200, array $headers = [], ReadableStream|string $body = '')
    {
        self::checkStatus($status);
        $this->reason = Status::reason($status);
        $this->setHeaders($headers);
        $this->body = is_string($body) ? new ReadableBuffer($body) : $body;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    /** The reason phrase sent after the status: the standard one unless set. */
    public function getReason(): string
    {
        return $this->reason;
    }

    public function setStatus(int $status, ?string $reason = null): void
    {
        self::checkStatus($status);
        if ($reason !== null && strpbrk($reason, "\r\n\0") !== false) {
            throw new \InvalidArgumentException('a reason phrase may not hold CR, LF or NUL');
        }
        $this->status = $status;
        $this->reason = $reason ?? Status::reason($status);
    }

    public function getBody(): ReadableStream
    {
        return $this->body;
    }

    public function setBody(ReadableStream|string $body): void
    {
        $this->body = is_string($body) ? new ReadableBuffer($body) : $body;
    }

    /** @return array<string, ResponseCookie> */
    public function getCookies(): array
    {
        return $this->cookies;
    }

    public function getCookie(string $name): ?ResponseCookie
    {
        return $this->cookies[$name] ?? null;
    }

    public function setCookie(ResponseCookie $cookie): void
    {
        $this->cookies[$cookie->getName()] = $cookie;
    }

    public function removeCookie(string $name): void
    {
        unset($this->cookies[$name]);
    }

    /**
     * Takes the connection over after this response: the status becomes 101, and once it is sent the closure gets the
     * socket (the protocol switched to is the closure's to speak).
     *
     * @param Closure(Socket, Request, Response): void $upgrade
     */
    public function upgrade(Closure $upgrade): void
    {
        $this->upgrade = $upgrade;
        $this->setStatus(101);
    }

    /** @return ?Closure(Socket, Request, Response): void */
    public function getUpgradeHandler(): ?Closure
    {
        return $this->upgrade;
    }

    private static function checkStatus(int $status): void
    {
        if ($status < 100 || $status > 599) {
            throw new \InvalidArgumentException("a status is 100 to 599, not {$status}");
        }
    }
}
