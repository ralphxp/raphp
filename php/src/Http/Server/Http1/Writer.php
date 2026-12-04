<?php

declare(strict_types=1);

namespace Raphp\Http\Server\Http1;

use Raphp\Http\Server\Response;

/**
 * Writes HTTP/1.1 response heads and chunked framing. The framing is decided by the caller: a `Content-Length`,
 * chunks, or (HTTP/1.0 without a length) the end of the connection.
 *
 * @internal
 */
final class Writer
{
    /** Headers the server sets itself: a handler's own values for them are dropped. */
    private const array FRAMING = ['content-length' => true, 'transfer-encoding' => true, 'connection' => true, 'keep-alive' => true];

    private static int $dateFor = -1;

    private static string $date = '';

    private function __construct() {}

    /**
     * @param ?int $contentLength the body's length; null with chunks, or until the connection closes
     * @param bool $keepAlive whether the connection stays open after this response
     */
    public static function head(Response $response, string $version, ?int $contentLength, bool $chunked, bool $keepAlive, string $date): string
    {
        $status = $response->getStatus();
        $head = "HTTP/{$version} {$status} {$response->getReason()}\r\n";
        foreach ($response->getHeaders() as $name => $values) {
            if (isset(self::FRAMING[$name]) && $status !== 101) {
                continue;
            }
            foreach ($values as $value) {
                $head .= "{$name}: {$value}\r\n";
            }
        }
        foreach ($response->getCookies() as $cookie) {
            $head .= 'set-cookie: ' . $cookie->toString() . "\r\n";
        }
        if (!$response->hasHeader('date')) {
            $head .= "date: {$date}\r\n";
        }
        if ($status === 101) {
            return $head . "\r\n";
        }
        if ($chunked) {
            $head .= "transfer-encoding: chunked\r\n";
        } elseif ($contentLength !== null && self::mayHaveBody($status)) {
            $head .= "content-length: {$contentLength}\r\n";
        }
        if (!$keepAlive) {
            $head .= "connection: close\r\n";
        } elseif ($version === '1.0') {
            $head .= "connection: keep-alive\r\n";
        }

        return $head . "\r\n";
    }

    /** One chunk of a chunked body; empty data gives nothing (an empty chunk would end the body). */
    public static function chunk(string $data): string
    {
        return $data === '' ? '' : dechex(strlen($data)) . "\r\n{$data}\r\n";
    }

    /** The end of a chunked body, without trailers. */
    public static function lastChunk(): string
    {
        return "0\r\n\r\n";
    }

    /** Whether a response with this status may carry a body (RFC 9110: not 1xx, 204, 304). */
    public static function mayHaveBody(int $status): bool
    {
        return $status >= 200 && $status !== 204 && $status !== 304;
    }

    /** The `Date` header's value for a time (IMF-fixdate); formatted once per second. */
    public static function date(int $time): string
    {
        if (self::$dateFor !== $time) {
            self::$dateFor = $time;
            self::$date = gmdate('D, d M Y H:i:s', $time) . ' GMT';
        }

        return self::$date;
    }
}
