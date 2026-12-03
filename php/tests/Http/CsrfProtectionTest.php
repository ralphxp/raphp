<?php

declare(strict_types=1);

namespace Raphp\Tests\Http;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Closure;
use InvalidArgumentException;
use League\Uri\Http;
use LogicException;
use Raphp\Http\CsrfProtection;
use Raphp\Http\FormReader;
use Raphp\Http\Session;
use Raphp\Http\Sessions;
use Raphp\Tests\Support\AsyncTestCase;

/**
 * CSRF protection (plan P9.4): safe methods pass; an unsafe request needs this site's origin and its session's token,
 * from a form field or a header; a token of another session, a changed one, or a cross-site origin is refused; tokens
 * are masked afresh; the form is read once.
 */
final class CsrfProtectionTest extends AsyncTestCase
{
    private Sessions $sessions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sessions = new Sessions();
    }

    public function testSafeMethodsPassWithNothing(): void
    {
        foreach (['GET', 'HEAD', 'OPTIONS', 'TRACE'] as $method) {
            self::assertSame(200, $this->send(new CsrfProtection(), $this->request($method, origin: 'https://evil.example'))->getStatus(), $method);
        }
    }

    public function testAFormWithTheSessionsTokenPassesAndTheHandlerReadsTheSameForm(): void
    {
        $forms = new FormReader();
        $csrf = new CsrfProtection(forms: $forms);
        [$cookie, $token] = $this->tokenFor($csrf);

        $seen = null;
        $response = $this->send($csrf, $this->request('POST', 'application/x-www-form-urlencoded', '_csrf=' . $token . '&title=Hi', $cookie, 'http://example.org'), static function (Request $request) use ($forms, &$seen): void {
            $seen = $forms->read($request)->value('title');
        });

        self::assertSame(200, $response->getStatus());
        self::assertSame('Hi', $seen, 'the form the middleware read is the one the handler gets');
    }

    public function testATokenInAHeaderOrAMultipartFormPasses(): void
    {
        $csrf = new CsrfProtection();
        [$cookie, $token] = $this->tokenFor($csrf);

        self::assertSame(200, $this->send($csrf, $this->request('POST', 'application/json', '{}', $cookie, headers: ['x-csrf-token' => $token]))->getStatus());
        $multipart = "--B\r\nContent-Disposition: form-data; name=\"_csrf\"\r\n\r\n{$token}\r\n--B--\r\n";
        self::assertSame(200, $this->send($csrf, $this->request('DELETE', 'multipart/form-data; boundary=B', $multipart, $cookie))->getStatus());
    }

    public function testEachTokenIsMaskedAfreshAndEveryOneWorks(): void
    {
        $csrf = new CsrfProtection();
        [$cookie, $first] = $this->tokenFor($csrf);
        $second = null;
        $this->send($csrf, $this->request('GET', cookie: $cookie), static function (Request $request) use (&$second): void {
            $second = CsrfProtection::token($request);
        });

        self::assertIsString($second);
        self::assertNotSame($first, $second);
        foreach ([$first, $second] as $token) {
            self::assertSame(200, $this->send($csrf, $this->request('POST', 'application/json', '', $cookie, headers: ['x-csrf-token' => $token]))->getStatus());
        }
    }

    public function testRefusedWithoutATokenWithAnotherSessionsTokenOrAChangedOne(): void
    {
        $csrf = new CsrfProtection();
        [$cookie, $token] = $this->tokenFor($csrf);
        [, $otherToken] = $this->tokenFor($csrf);
        $bytes = sodium_base642bin($token, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $bytes[40] = chr(ord($bytes[40]) ^ 1);
        $changed = sodium_bin2base64($bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);

        foreach ([
            [$this->request('POST', 'application/x-www-form-urlencoded', 'title=Hi', $cookie), 'no token (send it in the _csrf field or the X-CSRF-Token header)'],
            [$this->request('POST', 'application/json', '{}', $cookie), 'no token (send it in the _csrf field or the X-CSRF-Token header)'],
            [$this->request('POST', 'application/x-www-form-urlencoded', '_csrf=', $cookie), 'no token (send it in the _csrf field or the X-CSRF-Token header)'],
            [$this->request('POST', 'application/x-www-form-urlencoded', "_csrf={$otherToken}", $cookie), 'the token does not match this session'],
            [$this->request('POST', 'application/x-www-form-urlencoded', "_csrf={$token}"), 'the token does not match this session'],
            [$this->request('PUT', 'application/json', '', $cookie, headers: ['x-csrf-token' => $changed]), 'the token does not match this session'],
            [$this->request('PATCH', 'application/json', '', $cookie, headers: ['x-csrf-token' => substr($token, 0, 43)]), 'the token does not match this session'],
            [$this->request('POST', 'application/json', '', $cookie, headers: ['x-csrf-token' => '***']), 'the token does not match this session'],
        ] as $i => [$request, $why]) {
            $response = $this->send($csrf, $request);
            self::assertSame(403, $response->getStatus(), "#{$i}");
            self::assertSame("CSRF check failed: {$why}\n", \Amp\ByteStream\buffer($response->getBody()), "#{$i}");
        }
    }

    public function testACrossSiteOriginOrReferrerIsRefusedEvenWithAValidToken(): void
    {
        $csrf = new CsrfProtection(trustedOrigins: ['https://example.org', 'http://localhost:8080']);
        [$cookie, $token] = $this->tokenFor($csrf);
        $post = function (array $headers, string $url = 'http://example.org/form') use ($csrf, $cookie, $token): Response {
            $all = ['x-csrf-token' => $token];
            foreach ($headers as $name => $value) {
                if (is_string($name) && $name !== '' && is_string($value)) {
                    $all[$name] = $value;
                }
            }

            return $this->send($csrf, $this->request('POST', 'application/json', '', $cookie, headers: $all, url: $url));
        };

        foreach ([
            [['origin' => 'https://evil.example'], 'the request comes from https://evil.example'],
            [['origin' => 'http://example.org:8080'], 'the request comes from http://example.org:8080'],
            [['origin' => 'http://sub.example.org'], 'the request comes from http://sub.example.org'],
            [['origin' => 'null'], "the request's origin is not a web address"],
            [['referer' => 'https://evil.example/page?x=1'], 'the request comes from https://evil.example'],
            [['referer' => 'android-app://x'], "the request's referrer is not a web address"],
            [['origin' => 'https://evil.example', 'referer' => 'http://example.org/'], 'the request comes from https://evil.example'],
        ] as $i => [$headers, $why]) {
            $response = $post($headers);
            self::assertSame(403, $response->getStatus(), "#{$i}");
            self::assertSame("CSRF check failed: {$why}\n", \Amp\ByteStream\buffer($response->getBody()), "#{$i}");
        }

        foreach ([
            ['origin' => 'http://example.org'],
            ['origin' => 'HTTP://EXAMPLE.ORG:80'],
            ['origin' => 'https://example.org:443'],
            ['origin' => 'http://localhost:8080'],
            ['referer' => 'http://example.org/page'],
            [],
        ] as $i => $headers) {
            self::assertSame(200, $post($headers)->getStatus(), "allowed #{$i}");
        }
        self::assertSame(200, $post(['origin' => 'https://example.org:8443'], 'https://example.org:8443/form')->getStatus(), 'its own origin, with its port');
    }

    public function testRequestsExemptByYourRulePassUnchecked(): void
    {
        $csrf = new CsrfProtection(exempt: static fn(Request $request): bool => str_starts_with($request->getUri()->getPath(), '/api/') && $request->getHeader('cookie') === null);

        self::assertSame(200, $this->send($csrf, $this->request('POST', 'application/json', '{}', url: 'http://example.org/api/items', origin: 'https://evil.example'))->getStatus());
        self::assertSame(403, $this->send($csrf, $this->request('POST', 'application/json', '{}', url: 'http://example.org/items'))->getStatus());
    }

    public function testAFormThatCannotBeReadIsAnsweredWithItsStatus(): void
    {
        $csrf = new CsrfProtection(forms: new FormReader(maxTextBytes: 10));

        $response = $this->send($csrf, $this->request('POST', 'application/x-www-form-urlencoded', 'note=' . str_repeat('x', 20)));

        self::assertSame(413, $response->getStatus());
        self::assertSame('text/plain; charset=utf-8', $response->getHeader('content-type'));
        self::assertSame("the form is over 10 bytes\n", \Amp\ByteStream\buffer($response->getBody()));
    }

    public function testATrustedOriginMustBeJustAnOrigin(): void
    {
        foreach (['https://example.org/path', 'example.org', 'ftp://example.org', 'https://', 'not a url at all'] as $origin) {
            try {
                new CsrfProtection([$origin]);
                self::fail("accepted {$origin}");
            } catch (InvalidArgumentException $error) {
                self::assertStringStartsWith('a trusted origin is scheme://host or scheme://host:port', $error->getMessage());
            }
        }
        self::assertInstanceOf(CsrfProtection::class, new CsrfProtection(['https://example.org/', 'HTTPS://Example.org:8443']));
    }

    public function testTheTokenIsKeptOutOfTheSessionsValuesAndNeedsSessions(): void
    {
        $values = null;
        $field = null;
        $this->send(new CsrfProtection(), $this->request('GET'), static function (Request $request) use (&$values, &$field): void {
            $field = CsrfProtection::field($request);
            Session::of($request)->set('user', 'ada');
            $values = Session::of($request)->all();
        });

        self::assertSame(['user' => 'ada'], $values);
        self::assertIsString($field);
        self::assertMatchesRegularExpression('/\A<input type="hidden" name="_csrf" value="[A-Za-z0-9_-]{86}">\z/', $field);

        $this->expectException(LogicException::class);
        CsrfProtection::token($this->request('GET'));
    }

    /**
     * A new session and a token for it, as a page with a form would give out.
     *
     * @return array{string, string} the session cookie (`session=...`) and the token
     */
    private function tokenFor(CsrfProtection $csrf): array
    {
        $token = null;
        $response = $this->send($csrf, $this->request('GET'), static function (Request $request) use (&$token): void {
            $token = CsrfProtection::token($request);
        });
        $cookie = $response->getCookie('session');
        self::assertNotNull($cookie);
        self::assertIsString($token);

        return ['session=' . $cookie->getValue(), $token];
    }

    /** @param (Closure(Request): void)|null $handler */
    private function send(CsrfProtection $csrf, Request $request, ?Closure $handler = null): Response
    {
        $inner = new ClosureRequestHandler(static function (Request $request) use ($handler): Response {
            if ($handler !== null) {
                $handler($request);
            }

            return new Response(200);
        });

        return $this->sessions->handleRequest($request, new ClosureRequestHandler(static fn(Request $request): Response => $csrf->handleRequest($request, $inner)));
    }

    /**
     * @param non-empty-string $method
     * @param array<non-empty-string, string> $headers
     */
    private function request(string $method, string $type = '', string $body = '', ?string $cookie = null, ?string $origin = null, array $headers = [], string $url = 'http://example.org/form'): Request
    {
        $all = $headers;
        if ($type !== '') {
            $all['content-type'] = $type;
        }
        if ($cookie !== null) {
            $all['cookie'] = $cookie;
        }
        if ($origin !== null) {
            $all['origin'] = $origin;
        }

        return new Request(self::createStub(Client::class), $method, Http::new($url), $all, $body);
    }
}
