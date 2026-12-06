<?php

declare(strict_types=1);

namespace Raphp\Tests\Http;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Raphp\Http\Cors;
use Raphp\Http\Server\ClosureRequestHandler;
use Raphp\Http\Server\HttpErrorException;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Http\Uri;
use Raphp\Tests\Support\TestClient;

/**
 * CORS (plan P11.6), by the Fetch standard's rules: a preflight answered before the handler, 204 with what is allowed
 * or 403; other requests from an allowed origin get the allow headers; `Vary` kept right; credentials never with `*`.
 */
final class CorsTest extends TestCase
{
    private int $handled = 0;

    public function testAPreflightFromAnAllowedOriginIsAnsweredHere(): void
    {
        $cors = new Cors(['https://app.example'], methods: ['PUT', 'DELETE'], headers: ['Content-Type', 'X-Api-Key'], maxAge: 300);

        $response = $this->send($cors, 'OPTIONS', ['origin' => 'https://app.example', 'access-control-request-method' => 'DELETE', 'access-control-request-headers' => 'x-api-key, Content-Type']);

        self::assertSame(204, $response->getStatus());
        self::assertSame(0, $this->handled, 'the handler never sees a preflight');
        self::assertSame('https://app.example', $response->getHeader('access-control-allow-origin'));
        self::assertSame('PUT, DELETE', $response->getHeader('access-control-allow-methods'));
        self::assertSame('x-api-key, content-type', $response->getHeader('access-control-allow-headers'));
        self::assertSame('300', $response->getHeader('access-control-max-age'));
        self::assertNull($response->getHeader('access-control-allow-credentials'));
        self::assertSame('origin, access-control-request-method, access-control-request-headers', $response->getHeader('vary'));
    }

    public function testSafelistedMethodsNeedNotBeListed(): void
    {
        $cors = new Cors(['https://app.example'], methods: [], headers: ['content-type'], maxAge: 0);

        $response = $this->send($cors, 'OPTIONS', ['origin' => 'https://app.example', 'access-control-request-method' => 'POST', 'access-control-request-headers' => 'content-type']);

        self::assertSame(204, $response->getStatus());
        self::assertSame('POST', $response->getHeader('access-control-allow-methods'));
        self::assertNull($response->getHeader('access-control-max-age'), 'not kept');
        $none = $this->send($cors, 'OPTIONS', ['origin' => 'https://app.example', 'access-control-request-method' => 'GET']);
        self::assertSame(204, $none->getStatus());
        self::assertNull($none->getHeader('access-control-allow-headers'), 'none asked for');
        self::assertSame(204, $this->send($cors, 'OPTIONS', ['origin' => 'https://app.example', 'access-control-request-method' => 'GET', 'access-control-request-headers' => ' , '])->getStatus(), 'empty names are none');
    }

    public function testAPreflightThatAsksTooMuchIsRefused(): void
    {
        $cors = new Cors(['https://app.example', 'http://localhost:5173'], methods: ['PUT'], headers: ['content-type']);
        $ask = fn(string $origin, string $method, string $headers = ''): Response => $this->send($cors, 'OPTIONS', ['origin' => $origin, 'access-control-request-method' => $method, 'access-control-request-headers' => $headers]);

        foreach ([
            'CORS: the origin is not allowed' => $ask('https://evil.example', 'PUT'),
            'CORS: the origin is not allowed ' => $ask('null', 'PUT'),
            'CORS: the method DELETE is not allowed' => $ask('https://app.example', 'DELETE'),
            'CORS: the method put is not allowed' => $ask('https://app.example', 'put'),
            'CORS: a header is not allowed: x-secret' => $ask('https://app.example', 'PUT', 'content-type,x-secret'),
        ] as $reason => $response) {
            self::assertSame(403, $response->getStatus(), $reason);
            self::assertSame(trim($reason) . "\n", (string) $response->getBody()->read());
            self::assertNull($response->getHeader('access-control-allow-origin'));
            self::assertStringContainsString('origin', (string) $response->getHeader('vary'));
        }
        self::assertSame(204, $ask('http://localhost:5173', 'PUT', 'Content-Type')->getStatus(), 'another listed origin');
        self::assertSame(0, $this->handled);
    }

    public function testAnOptionsRequestThatIsNotAPreflightIsHandled(): void
    {
        $cors = new Cors(['https://app.example']);

        self::assertSame(200, $this->send($cors, 'OPTIONS', ['origin' => 'https://app.example'])->getStatus());
        self::assertSame(200, $this->send($cors, 'OPTIONS', ['access-control-request-method' => 'PUT'])->getStatus(), 'no origin: not from a browser\'s other site');
        self::assertSame(200, $this->send($cors, 'GET', ['origin' => 'https://app.example', 'access-control-request-method' => 'DELETE'])->getStatus(), 'only OPTIONS is a preflight');
        self::assertSame(3, $this->handled);
    }

    public function testARequestFromAnAllowedOriginCanBeRead(): void
    {
        $cors = new Cors(['https://app.example'], exposedHeaders: ['x-request-id', 'x-total'], credentials: true);

        $response = $this->send($cors, 'GET', ['origin' => 'https://APP.example:443'], ['vary' => 'Accept-Encoding']);

        self::assertSame(1, $this->handled);
        self::assertSame('https://APP.example:443', $response->getHeader('access-control-allow-origin'), 'as the browser sent it');
        self::assertSame('true', $response->getHeader('access-control-allow-credentials'));
        self::assertSame('x-request-id, x-total', $response->getHeader('access-control-expose-headers'));
        self::assertSame('Accept-Encoding, origin', $response->getHeader('vary'), 'kept, and added to');
        self::assertNull($response->getHeader('access-control-allow-methods'), 'only for a preflight');
    }

    public function testARequestFromAnotherOriginIsHandledButCannotBeRead(): void
    {
        $cors = new Cors(['https://app.example'], exposedHeaders: ['x-total'], credentials: true);

        foreach (['https://evil.example', 'http://app.example', 'https://app.example:8443', 'null', 'not a url'] as $origin) {
            $response = $this->send($cors, 'POST', ['origin' => $origin]);
            self::assertSame(200, $response->getStatus(), $origin);
            self::assertNull($response->getHeader('access-control-allow-origin'), $origin);
            self::assertNull($response->getHeader('access-control-allow-credentials'), $origin);
            self::assertNull($response->getHeader('access-control-expose-headers'), $origin);
            self::assertSame('origin', $response->getHeader('vary'), $origin);
        }
        self::assertSame('origin', $this->send($cors, 'GET', [])->getHeader('vary'), 'no origin: the answer still varies with it');
        self::assertSame('*', $this->send($cors, 'GET', [], ['vary' => '*'])->getHeader('vary'), 'already varies with everything');
        self::assertSame('Origin', $this->send($cors, 'GET', ['origin' => 'https://app.example'], ['vary' => 'Origin'])->getHeader('vary'), 'not twice');
    }

    public function testARefusalFromFurtherInCarriesTheHeaders(): void
    {
        $cors = new Cors(['https://app.example'], exposedHeaders: ['retry-after']);
        $refuse = static fn(): Response => throw new HttpErrorException(429, 'Too many requests', null, ['Retry-After' => '30']);

        $error = $this->thrown($cors, ['origin' => 'https://app.example'], $refuse);
        self::assertSame(429, $error->getStatus());
        self::assertSame('Too many requests', $error->getReason());
        self::assertInstanceOf(HttpErrorException::class, $error->getPrevious());
        self::assertSame(['retry-after' => '30', 'vary' => 'origin', 'access-control-allow-origin' => 'https://app.example', 'access-control-expose-headers' => 'retry-after'], $error->getHeaders());

        self::assertSame(['retry-after' => '30', 'vary' => 'origin'], $this->thrown($cors, ['origin' => 'https://evil.example'], $refuse)->getHeaders(), 'another origin: still not readable');
        self::assertSame(['retry-after' => '30', 'access-control-allow-origin' => '*'], $this->thrown(new Cors(['*']), ['origin' => 'https://evil.example'], $refuse)->getHeaders());
    }

    public function testAnyOrigin(): void
    {
        $cors = new Cors(['*'], methods: ['PATCH'], headers: ['*']);

        $simple = $this->send($cors, 'GET', ['origin' => 'https://anyone.example']);
        self::assertSame('*', $simple->getHeader('access-control-allow-origin'));
        self::assertNull($simple->getHeader('vary'), 'the same answer for every origin');
        self::assertNull($this->send($cors, 'GET', [])->getHeader('vary'));

        $preflight = $this->send($cors, 'OPTIONS', ['origin' => 'null', 'access-control-request-method' => 'PATCH', 'access-control-request-headers' => 'x-anything, x-else']);
        self::assertSame(204, $preflight->getStatus());
        self::assertSame('*', $preflight->getHeader('access-control-allow-origin'));
        self::assertSame('x-anything, x-else', $preflight->getHeader('access-control-allow-headers'), 'any header: the ones asked for');
        self::assertSame('access-control-request-method, access-control-request-headers', $preflight->getHeader('vary'), 'not with the origin');
    }

    public function testMistakesAreRefusedAtTheStart(): void
    {
        foreach ([
            'credentials cannot go with any origin' => static fn() => new Cors(['*'], credentials: true),
            'at least one origin' => static fn() => new Cors([]),
            'not "https://app.example/path"' => static fn() => new Cors(['https://app.example/path']),
            'not "app.example"' => static fn() => new Cors(['app.example']),
            'not "ftp://app.example"' => static fn() => new Cors(['ftp://app.example']),
            'not "https://app.example:443"' => static fn() => new Cors(['https://app.example:443']),
            '"x y" is not a method or header name' => static fn() => new Cors(['https://a.example'], headers: ['x y']),
            "\"GET\r\n\" is not a method or header name" => static fn() => new Cors(['https://a.example'], methods: ["GET\r\n"]),
            'name the methods' => static fn() => new Cors(['https://a.example'], methods: ['*']),
            'name the methods and the exposed headers' => static fn() => new Cors(['https://a.example'], exposedHeaders: ['*']),
            '0 seconds or more' => static fn() => new Cors(['https://a.example'], maxAge: -1),
        ] as $message => $make) {
            try {
                $make();
                self::fail("accepted: {$message}");
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString($message, $error->getMessage());
            }
        }
        self::assertInstanceOf(Cors::class, new Cors(['HTTPS://App.Example/', 'http://localhost:8080']), 'case and a trailing slash');
    }

    /**
     * @param array<non-empty-string, string> $headers
     * @param Closure(): Response $handler
     */
    private function thrown(Cors $cors, array $headers, Closure $handler): HttpErrorException
    {
        try {
            $cors->handleRequest(new Request(TestClient::make(), 'GET', Uri::parse('https://api.example/things'), $headers), new ClosureRequestHandler($handler));
        } catch (HttpErrorException $error) {
            return $error;
        }
        self::fail('nothing thrown');
    }

    /**
     * @param non-empty-string $method
     * @param array<non-empty-string, string> $headers
     * @param array<non-empty-string, string> $responseHeaders
     */
    private function send(Cors $cors, string $method, array $headers, array $responseHeaders = []): Response
    {
        $request = new Request(TestClient::make(), $method, Uri::parse('https://api.example/things'), $headers);

        return $cors->handleRequest($request, new ClosureRequestHandler(function () use ($responseHeaders): Response {
            ++$this->handled;

            return new Response(200, $responseHeaders, 'ok');
        }));
    }
}
