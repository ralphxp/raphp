<?php

declare(strict_types=1);

namespace Raphp\Tests\Http\Server\Http1;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Raphp\Http\Server\Http1\ParseError;
use Raphp\Http\Server\Http1\Parser;
use Raphp\Http\Server\Http1\RequestHead;

/** The HTTP/1.1 request parser (plan P10.4b): requests, bodies, pipelining, limits, and the smuggling cases refused. */
final class ParserTest extends TestCase
{
    public function testARequestWithHeaders(): void
    {
        $events = (new Parser())->feed("\r\nGET /path?q=1 HTTP/1.1\r\nHost: example.org\r\nX-Two: a\r\nx-two:\tb \r\nEmpty:\r\n\r\n");

        self::assertCount(2, $events);
        $head = $events[0];
        self::assertInstanceOf(RequestHead::class, $head);
        self::assertSame(['GET', '/path?q=1', '1.1'], [$head->method, $head->target, $head->version]);
        self::assertSame([['Host', 'example.org'], ['X-Two', 'a'], ['x-two', 'b'], ['Empty', '']], $head->headers, 'names as sent, values trimmed, in order');
        self::assertFalse($head->hasBody());
        self::assertTrue($events[1], 'a request without a body ends with its head');
    }

    public function testAFixedBodyAndPipelinedRequestsOneAtATime(): void
    {
        $parser = new Parser();
        $events = $parser->feed("POST /a HTTP/1.1\r\nContent-Length: 5\r\n\r\nhelloGET /b HTTP/1.0\r\n\r\nGET /c HTTP/1.1\r\n");

        self::assertSame(['/a', 'hello', true], self::summary($events));
        self::assertSame([], $parser->feed("\r\n"), 'paused after a request: nothing read until next()');
        self::assertSame(['/b 1.0', true], self::summary($parser->next(), withVersion: true));
        self::assertSame(['/c', true], self::summary($parser->next()));
        self::assertSame([], $parser->next());
        self::assertSame('', $parser->rest());
    }

    public function testAChunkedBody(): void
    {
        $events = (new Parser())->feed("POST / HTTP/1.1\r\nTransfer-Encoding: Chunked\r\n\r\n5;name=value;q=\"a b\"\r\nhello\r\nA\r\n0123456789\r\n0\r\n\r\n");

        self::assertSame(['/', 'hello', '0123456789', true], self::summary($events));
        $head = $events[0];
        self::assertInstanceOf(RequestHead::class, $head);
        self::assertTrue($head->chunked);
        self::assertNull($head->contentLength);
    }

    public function testTheBytesAfterAnUpgradeRequestAreKept(): void
    {
        $parser = new Parser();
        $parser->feed("GET /chat HTTP/1.1\r\nUpgrade: websocket\r\n\r\n\x81\x05hello");

        self::assertSame("\x81\x05hello", $parser->rest(), 'for the protocol switched to');
    }

    public function testAnyWayOfCuttingTheBytesGivesTheSameRequests(): void
    {
        $wire = "POST /x HTTP/1.1\r\nContent-Length: 3\r\n\r\nabcPOST /y HTTP/1.1\r\nTransfer-Encoding: chunked\r\n\r\n3\r\ndef\r\n0\r\n\r\nGET /z HTTP/1.1\r\n\r\n";
        $whole = self::all(new Parser(), [$wire]);
        mt_srand(4);
        for ($run = 0; $run < 300; $run++) {
            $pieces = [];
            for ($at = 0; $at < strlen($wire);) {
                $length = mt_rand(1, 9);
                $pieces[] = substr($wire, $at, $length);
                $at += $length;
            }
            self::assertSame($whole, self::all(new Parser(), $pieces), 'cut as ' . json_encode($pieces));
        }
        self::assertSame(['/x', 'abc', true, '/y', 'def', true, '/z', true], $whole);
    }

    /** @return iterable<string, array{string, int}> */
    public static function refused(): iterable
    {
        // request smuggling: one request that two servers could read differently
        yield 'Content-Length and Transfer-Encoding' => ["POST / HTTP/1.1\r\nContent-Length: 4\r\nTransfer-Encoding: chunked\r\n\r\n", 400];
        yield 'two different lengths' => ["POST / HTTP/1.1\r\nContent-Length: 4\r\nContent-Length: 5\r\n\r\n", 400];
        yield 'a length list that differs' => ["POST / HTTP/1.1\r\nContent-Length: 4, 5\r\n\r\n", 400];
        yield 'a length that is not a number' => ["POST / HTTP/1.1\r\nContent-Length: 4a\r\n\r\n", 400];
        yield 'a signed length' => ["POST / HTTP/1.1\r\nContent-Length: +4\r\n\r\n", 400];
        yield 'a huge length' => ["POST / HTTP/1.1\r\nContent-Length: 99999999999999999999\r\n\r\n", 400];
        yield 'a coding other than chunked' => ["POST / HTTP/1.1\r\nTransfer-Encoding: gzip, chunked\r\n\r\n", 501];
        yield 'chunked twice' => ["POST / HTTP/1.1\r\nTransfer-Encoding: chunked\r\nTransfer-Encoding: chunked\r\n\r\n", 501];
        yield 'Transfer-Encoding in HTTP/1.0' => ["POST / HTTP/1.0\r\nTransfer-Encoding: chunked\r\n\r\n", 400];
        yield 'obsolete line folding' => ["GET / HTTP/1.1\r\nX-A: one\r\n two\r\n\r\n", 400];
        yield 'whitespace before the colon' => ["GET / HTTP/1.1\r\nContent-Length : 5\r\n\r\n", 400];
        yield 'a bare LF in the head' => ["GET / HTTP/1.1\nHost: a\r\n\r\n", 400];
        yield 'a bare LF before the head is complete' => ["GET / HTTP/1.1\nHost: a\n", 400];
        yield 'a bare CR' => ["GET / HTTP/1.1\r\nX-A: a\rb\r\n\r\n", 400];
        yield 'a malformed chunk size' => ["POST / HTTP/1.1\r\nTransfer-Encoding: chunked\r\n\r\nzz\r\n", 400];
        yield 'a chunk size with a sign' => ["POST / HTTP/1.1\r\nTransfer-Encoding: chunked\r\n\r\n-5\r\n", 400];
        yield 'a chunk size too large' => ["POST / HTTP/1.1\r\nTransfer-Encoding: chunked\r\n\r\nFFFFFFFFFFFFFFFFF\r\n", 400];
        yield 'junk instead of the CRLF after a chunk' => ["POST / HTTP/1.1\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabcXY5\r\nhello\r\n0\r\n\r\n", 400];
        yield 'a chunk longer than its size' => ["POST / HTTP/1.1\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabcd\r\n", 400];
        yield 'a chunk size line with a bare LF' => ["POST / HTTP/1.1\r\nTransfer-Encoding: chunked\r\n\r\n3\nabc", 400];
        yield 'trailers' => ["POST / HTTP/1.1\r\nTransfer-Encoding: chunked\r\n\r\n0\r\nX-Trailer: 1\r\n\r\n", 400];
        // malformed requests
        yield 'HTTP/2 preface' => ["PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n", 505];
        yield 'HTTP/1.2' => ["GET / HTTP/1.2\r\n\r\n", 505];
        yield 'no version' => ["GET /\r\n\r\n", 400];
        yield 'two spaces' => ["GET  / HTTP/1.1\r\n\r\n", 400];
        yield 'a method that is not a token' => ["G(T / HTTP/1.1\r\n\r\n", 400];
        yield 'a control character in the target' => ["GET /a\x01b HTTP/1.1\r\n\r\n", 400];
        yield 'a control character in a value' => ["GET / HTTP/1.1\r\nX-A: a\x00b\r\n\r\n", 400];
        yield 'a line without a colon' => ["GET / HTTP/1.1\r\nno colon\r\n\r\n", 400];
        yield 'a line without a name' => ["GET / HTTP/1.1\r\n: value\r\n\r\n", 400];
    }

    #[DataProvider('refused')]
    public function testRefused(string $wire, int $status): void
    {
        $parser = new Parser();
        $events = $parser->feed($wire);
        $error = end($events);

        self::assertInstanceOf(ParseError::class, $error, 'the last event is the refusal');
        self::assertSame($status, $error->status, $error->reason);
        self::assertSame([], $parser->feed("GET / HTTP/1.1\r\n\r\n"), 'and nothing is read after it');
    }

    public function testTheReasonNamesWhatWasRefused(): void
    {
        $events = (new Parser())->feed("GET / HTTP/1.1\r\nX-A: one\r\n two\r\n\r\n");
        $error = end($events);

        self::assertInstanceOf(ParseError::class, $error);
        self::assertSame('obsolete line folding is not accepted', $error->reason);
    }

    public function testListsOfTheSameLengthAreOneLength(): void
    {
        $events = (new Parser())->feed("POST / HTTP/1.1\r\nContent-Length: 3, 3\r\nContent-Length: 3\r\n\r\nabc");

        self::assertSame(['/', 'abc', true], self::summary($events));
    }

    public function testLimits(): void
    {
        $limited = static fn(): Parser => new Parser(headerBytes: 200, headerCount: 3);
        $status = static function (array $events): ?int {
            $last = end($events);

            return $last instanceof ParseError ? $last->status : null;
        };

        self::assertSame(414, $status($limited()->feed('GET /' . str_repeat('a', 250))), 'a request line that never ends');
        self::assertSame(431, $status($limited()->feed("GET / HTTP/1.1\r\nX-A: " . str_repeat('a', 250))), 'headers that never end');
        self::assertSame(431, $status($limited()->feed("GET / HTTP/1.1\r\nX-A: " . str_repeat('a', 190) . "\r\n\r\n")), 'a whole head over the limit');
        self::assertSame(431, $status($limited()->feed("GET / HTTP/1.1\r\nA: 1\r\nB: 2\r\nC: 3\r\nD: 4\r\n\r\n")), 'more header lines than allowed');
        self::assertNull($status($limited()->feed("GET / HTTP/1.1\r\nA: 1\r\nB: 2\r\nC: 3\r\n\r\n")), 'exactly the number allowed');
        self::assertSame(400, $status($limited()->feed("POST / HTTP/1.1\r\nTransfer-Encoding: chunked\r\n\r\n" . str_repeat("1\r\na\r\n", 100))), 'one-byte chunks without end: their lines count against the head limit');
    }

    /**
     * @param list<string> $pieces
     *
     * @return list<string|true>
     */
    private static function all(Parser $parser, array $pieces): array
    {
        $out = [];
        $body = '';
        foreach ($pieces as $piece) {
            $events = $parser->feed($piece);
            while (true) {
                foreach ($events as $event) {
                    if ($event instanceof RequestHead) {
                        $out[] = $event->target;
                    } elseif (is_string($event)) {
                        $body .= $event;
                    } elseif ($event === true) {
                        if ($body !== '') {
                            $out[] = $body;
                            $body = '';
                        }
                        $out[] = true;
                    } else {
                        $out[] = 'error ' . $event->status;
                    }
                }
                if ($events === [] || end($events) !== true) {
                    break;
                }
                $events = $parser->next();
            }
        }

        return $out;
    }

    /**
     * @param list<RequestHead|string|true|ParseError> $events
     *
     * @return list<string|true>
     */
    private static function summary(array $events, bool $withVersion = false): array
    {
        $out = [];
        foreach ($events as $event) {
            $out[] = match (true) {
                $event instanceof RequestHead => $event->target . ($withVersion ? " {$event->version}" : ''),
                $event instanceof ParseError => "error {$event->status}",
                default => $event,
            };
        }

        return $out;
    }
}
