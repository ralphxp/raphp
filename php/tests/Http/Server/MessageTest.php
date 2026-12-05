<?php

declare(strict_types=1);

namespace Raphp\Tests\Http\Server;

use PHPUnit\Framework\TestCase;
use Raphp\Http\Cookie\ResponseCookie;
use Raphp\Http\Server\Client;
use Raphp\Http\Server\ClosureRequestHandler;
use Raphp\Http\Server\HttpErrorException;
use Raphp\Http\Server\Middleware;
use Raphp\Http\Server\MissingAttributeError;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestBody;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;

use function Raphp\Http\Server\stackMiddleware;

use Raphp\Http\Server\Status;
use Raphp\Http\Uri;
use Raphp\Socket\InternetAddress;

use function Raphp\Stream\buffer;

use Raphp\Stream\BufferException;
use Raphp\Stream\ReadableIterableStream;

/** Raphp's own request and response (plan P10.4a). */
final class MessageTest extends TestCase
{
    public function testHeadersAreCaseInsensitiveAndKeepEveryValue(): void
    {
        $response = new Response(200, ['Content-Type' => 'text/plain', 'X-Many' => ['a', 'b']]);
        $response->addHeader('x-MANY', 'c');

        self::assertSame('text/plain', $response->getHeader('content-type'));
        self::assertSame('text/plain', $response->getHeader('Content-TYPE'));
        self::assertSame(['a', 'b', 'c'], $response->getHeaderArray('X-Many'));
        self::assertSame(['content-type' => ['text/plain'], 'x-many' => ['a', 'b', 'c']], $response->getHeaders());
        self::assertTrue($response->hasHeader('CONTENT-TYPE'));
        $response->setHeader('x-many', 'd');
        self::assertSame(['d'], $response->getHeaderArray('x-many'));
        $response->setHeader('x-many', []);
        self::assertFalse($response->hasHeader('x-many'), 'no values: no header');
        $response->removeHeader('Content-Type');
        self::assertNull($response->getHeader('content-type'));
        self::assertSame([], $response->getHeaderArray('missing'));
    }

    public function testWhatWouldSplitAHeaderIsRefusedWhenSet(): void
    {
        $response = new Response();
        foreach ([['x-a', "one\r\nSet-Cookie: evil=1"], ['x-a', "bare\nlf"], ['x-a', "nul\0"], ['bad name', 'v'], ['bad:name', 'v'], ['', 'v'], ["x-\r\n", 'v']] as [$name, $value]) {
            try {
                $response->setHeader($name, $value);
                self::fail('took ' . json_encode([$name, $value]));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $response->setStatus(200, "OK\r\nX-Injected: 1");
    }

    public function testARequest(): void
    {
        $request = self::request('https://example.org/search?q=two+words&tag=a&tag=b%20c&empty=&flag&%C3%A9=%C3%A8', ['Cookie' => ['session=abc; theme="dark"', 'session=second; =nameless; broken; bad=a b']]);

        self::assertSame('GET', $request->getMethod());
        self::assertSame('/search', $request->getUri()->getPath());
        self::assertSame('1.1', $request->getProtocolVersion());
        self::assertSame('two words', $request->getQueryParameter('q'));
        self::assertSame(['a', 'b c'], $request->getQueryParameterArray('tag'));
        self::assertSame('', $request->getQueryParameter('empty'));
        self::assertSame('', $request->getQueryParameter('flag'), 'a name without "=" has an empty value');
        self::assertSame('è', $request->getQueryParameter('é'));
        self::assertNull($request->getQueryParameter('missing'));
        self::assertSame(['session' => 'abc', 'theme' => 'dark'], array_map(static fn($cookie): string => $cookie->getValue(), $request->getCookies()), 'the first of a name wins; quotes taken off; the malformed left out');
        self::assertSame('abc', $request->getCookie('session')?->getValue());
        self::assertNull($request->getCookie('missing'));

        $request->setUri(Uri::parse('/other?q=new'));
        self::assertSame('new', $request->getQueryParameter('q'), 'a new URI, a new query');
        self::assertSame(42, $request->getClient()->getId());
        self::assertSame('192.0.2.1:5000', (string) $request->getClient()->getRemoteAddress());
        self::assertNull($request->getClient()->getTlsInfo());
    }

    public function testAttributes(): void
    {
        $request = self::request();
        self::assertFalse($request->hasAttribute('user'));
        $request->setAttribute('user', null);
        self::assertTrue($request->hasAttribute('user'), 'null is a value');
        self::assertNull($request->getAttribute('user'));
        self::assertSame(['user' => null], $request->getAttributes());
        $request->removeAttribute('user');
        $this->expectException(MissingAttributeError::class);
        $request->getAttribute('user');
    }

    public function testAMethodIsAToken(): void
    {
        foreach (['', 'GET /', "PO\nST"] as $bad) {
            try {
                self::request(method: $bad);
                self::fail("took {$bad}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $request = self::request(method: 'PATCH');
        $this->expectException(\InvalidArgumentException::class);
        $request->setMethod('BAD METHOD');
    }

    public function testAResponse(): void
    {
        $response = new Response(404, [], 'not here');
        self::assertSame('Not Found', $response->getReason());
        self::assertSame('not here', buffer($response->getBody()));
        $response->setStatus(299, 'Custom');
        self::assertSame([299, 'Custom'], [$response->getStatus(), $response->getReason()]);
        $response->setStatus(299);
        self::assertSame('', $response->getReason(), 'no standard phrase: none');
        self::assertSame('', Status::reason(799));

        $response->setCookie(new ResponseCookie('a', '1'));
        $response->setCookie(new ResponseCookie('a', '2'));
        self::assertSame('2', $response->getCookie('a')?->getValue(), 'one cookie per name, the last set');
        $response->removeCookie('a');
        self::assertSame([], $response->getCookies());

        $response->upgrade(static function (): void {});
        self::assertSame(101, $response->getStatus());
        self::assertNotNull($response->getUpgradeHandler());
        foreach ([99, 600] as $bad) {
            try {
                new Response($bad);
                self::fail("took {$bad}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testARequestBody(): void
    {
        $raised = [];
        $body = new RequestBody(new ReadableIterableStream(['ab', 'cd']), static function (int $size) use (&$raised): void {
            $raised[] = $size;
        });
        $body->increaseSizeLimit(1000);
        self::assertSame([1000], $raised);
        self::assertSame('abcd', $body->buffer());
        self::assertFalse($body->isReadable());

        try {
            (new RequestBody(new ReadableIterableStream(['ab', 'cd'])))->buffer(limit: 3);
            self::fail('over the limit');
        } catch (BufferException) {
        }
        self::assertSame('whole', (new RequestBody('whole'))->buffer());
        $this->expectException(\InvalidArgumentException::class);
        $body->increaseSizeLimit(-1);
    }

    public function testMiddlewareRunsOutermostFirst(): void
    {
        /** @var \ArrayObject<int, string> $trace */
        $trace = new \ArrayObject();
        $layer = static fn(string $name): Middleware => new class ($name, $trace) implements Middleware {
            /** @param \ArrayObject<int, string> $trace */
            public function __construct(private readonly string $name, private readonly \ArrayObject $trace) {}

            public function handleRequest(Request $request, RequestHandler $requestHandler): Response
            {
                $this->trace[] = "{$this->name} in";
                $response = $requestHandler->handleRequest($request);
                $this->trace[] = "{$this->name} out";

                return $response;
            }
        };
        $handler = stackMiddleware(new ClosureRequestHandler(static function () use ($trace): Response {
            $trace[] = 'handler';

            return new Response();
        }), $layer('outer'), $layer('inner'));

        $handler->handleRequest(self::request());

        self::assertSame(['outer in', 'inner in', 'handler', 'inner out', 'outer out'], $trace->getArrayCopy());
    }

    public function testAnHttpErrorIsAnErrorStatus(): void
    {
        $error = new HttpErrorException(403, 'not yours');
        self::assertSame([403, 'not yours'], [$error->getStatus(), $error->getReason()]);
        $this->expectException(\InvalidArgumentException::class);
        new HttpErrorException(302);
    }

    /** @param array<string, string|list<string>> $headers */
    private static function request(string $uri = 'http://example.org/', array $headers = [], string $method = 'GET'): Request
    {
        return new Request(new Client(42, new InternetAddress('192.0.2.1', 5000), new InternetAddress('192.0.2.2', 80)), $method, Uri::parse($uri), $headers);
    }
}
