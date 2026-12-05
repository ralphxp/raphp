<?php

declare(strict_types=1);

namespace Raphp\Tests\Http\Server\Http1;

use PHPUnit\Framework\TestCase;
use Raphp\Http\Cookie\ResponseCookie;
use Raphp\Http\Server\Http1\Writer;
use Raphp\Http\Server\Response;

/** The HTTP/1.1 response writer (plan P10.4b). */
final class WriterTest extends TestCase
{
    private const string DATE = 'Fri, 04 Dec 2026 10:00:00 GMT';

    public function testAHeadWithALength(): void
    {
        $response = new Response(200, ['Content-Type' => 'text/plain', 'X-Many' => ['a', 'b'], 'Content-Length' => '999', 'Transfer-Encoding' => 'gzip', 'Connection' => 'upgrade']);
        $response->setCookie(new ResponseCookie('session', 'abc'));

        self::assertSame(
            "HTTP/1.1 200 OK\r\ncontent-type: text/plain\r\nx-many: a\r\nx-many: b\r\nset-cookie: session=abc; HttpOnly\r\ndate: " . self::DATE . "\r\ncontent-length: 5\r\n\r\n",
            Writer::head($response, '1.1', 5, false, true, self::DATE),
            'the framing headers are the server\'s, not the handler\'s',
        );
    }

    public function testChunkedClosingAndHttp10(): void
    {
        self::assertSame("HTTP/1.1 200 OK\r\ndate: " . self::DATE . "\r\ntransfer-encoding: chunked\r\n\r\n", Writer::head(new Response(), '1.1', null, true, true, self::DATE));
        self::assertSame("HTTP/1.1 500 Internal Server Error\r\ndate: " . self::DATE . "\r\ncontent-length: 0\r\nconnection: close\r\n\r\n", Writer::head(new Response(500), '1.1', 0, false, false, self::DATE));
        self::assertSame("HTTP/1.0 200 OK\r\ndate: " . self::DATE . "\r\ncontent-length: 2\r\nconnection: keep-alive\r\n\r\n", Writer::head(new Response(), '1.0', 2, false, true, self::DATE));
        self::assertSame("HTTP/1.1 204 No Content\r\ndate: " . self::DATE . "\r\n\r\n", Writer::head(new Response(204), '1.1', 0, false, true, self::DATE), 'no length for a status without a body');
        self::assertSame("HTTP/1.1 200 OK\r\ndate: mine\r\ncontent-length: 0\r\n\r\n", Writer::head(new Response(200, ['date' => 'mine']), '1.1', 0, false, true, self::DATE), 'a date of the handler\'s own is kept');
    }

    public function testAnUpgradeKeepsItsConnectionHeaders(): void
    {
        $response = new Response(200, ['Connection' => 'Upgrade', 'Upgrade' => 'websocket']);
        $response->upgrade(static function (): void {});

        self::assertSame("HTTP/1.1 101 Switching Protocols\r\nconnection: Upgrade\r\nupgrade: websocket\r\ndate: " . self::DATE . "\r\n\r\n", Writer::head($response, '1.1', null, false, true, self::DATE));
    }

    public function testChunksAndDates(): void
    {
        self::assertSame("5\r\nhello\r\n", Writer::chunk('hello'));
        self::assertSame("1a\r\n" . str_repeat('x', 26) . "\r\n", Writer::chunk(str_repeat('x', 26)));
        self::assertSame('', Writer::chunk(''), 'an empty chunk would end the body');
        self::assertSame("0\r\n\r\n", Writer::lastChunk());
        self::assertSame('Thu, 01 Jan 1970 00:00:00 GMT', Writer::date(0));
        self::assertFalse(Writer::mayHaveBody(101));
        self::assertFalse(Writer::mayHaveBody(304));
        self::assertTrue(Writer::mayHaveBody(200));
    }
}
