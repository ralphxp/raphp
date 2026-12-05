<?php

declare(strict_types=1);

namespace Raphp\Tests\Http;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Raphp\Crypto\Crypto;
use Raphp\Http\Cookies;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Http\Uri;
use Raphp\Tests\Support\FrozenClock;
use Raphp\Tests\Support\TestClient;

/**
 * Cookies (plan P9.1): the safe defaults, plain values of any text, signed and sealed cookies refused when changed,
 * moved to another name, made with another key or expired, key rotation, and the checks on names, sizes and options.
 */
final class CookiesTest extends TestCase
{
    private string $key;

    protected function setUp(): void
    {
        $this->key = Crypto::newKey();
    }

    public function testTheDefaultsAreHttpOnlyLaxAndTheWholeSiteAndSecureOnlyOverTls(): void
    {
        $cookies = new Cookies();

        $plain = $this->setOne($cookies, 'theme', 'dark', 'http://example.org/');
        self::assertSame('theme=dark; Path=/; HttpOnly; SameSite=Lax', $plain);

        $tls = $this->setOne($cookies, 'theme', 'dark', 'https://example.org/');
        self::assertSame('theme=dark; Path=/; Secure; HttpOnly; SameSite=Lax', $tls);

        self::assertStringContainsString('; Secure', $this->setOne(new Cookies(secure: true), 'a', 'b', 'http://example.org/'));
        self::assertStringNotContainsString('Secure', $this->setOne(new Cookies(secure: false), 'a', 'b', 'https://example.org/'));
        self::assertStringContainsString('; Secure', $this->setOne(new Cookies(sameSite: 'None'), 'a', 'b', 'http://example.org/'), 'SameSite=None needs Secure');
        self::assertSame('a=b; Path=/app; Domain=example.org; HttpOnly; SameSite=Strict', $this->setOne(new Cookies(sameSite: 'Strict', path: '/app', domain: 'example.org'), 'a', 'b', 'http://example.org/'));
        self::assertSame('a=b; Path=/; HttpOnly', $this->setOne(new Cookies(sameSite: null), 'a', 'b', 'http://example.org/'));
    }

    public function testAPlainValueOfAnyTextRoundTrips(): void
    {
        $cookies = new Cookies();
        $value = "a b;c=d,\"é\"\u{1F600}";

        $header = $this->setOne($cookies, 'note', $value);

        self::assertStringNotContainsString(';c=', $header, 'encoded, so it cannot add attributes');
        self::assertSame($value, $cookies->get($this->requestWith($header), 'note'));
        self::assertNull($cookies->get($this->request(), 'note'));
    }

    public function testMaxAgeAndForgetting(): void
    {
        $cookies = new Cookies();

        self::assertStringContainsString('; Max-Age=60', $this->setOne($cookies, 'a', 'b', maxAge: 60));

        self::assertSame('a=; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0; Path=/; HttpOnly; SameSite=Lax', $this->forgetOne($cookies, 'a'), 'deleted by the browser at once');
        self::assertStringContainsString('; Expires=Thu, 01 Jan 1970', $this->setOne($cookies, 'a', 'b', maxAge: 0), 'maxAge 0 is never left out');
    }

    public function testASignedCookieIsReadableAndRefusedWhenChanged(): void
    {
        $cookies = new Cookies([$this->key]);
        $header = $this->setOne($cookies, 'user', '42', signed: true);

        self::assertSame('42', $cookies->getSigned($this->requestWith($header), 'user'));
        $value = $this->valueOf($header);
        [$format, $payload, $mac] = explode('.', $value);
        self::assertStringEndsWith('42', sodium_base642bin($payload, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING), 'the value itself is readable');
        $changed = sodium_bin2base64(substr(sodium_base642bin($payload, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING), 0, 8) . '43', SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        foreach ([
            "{$format}.{$changed}.{$mac}",
            "{$format}.{$payload}.{$payload}",
            "{$format}.{$payload}",
            "{$format}.{$payload}.{$mac}.x",
            "s2.{$payload}.{$mac}",
            "{$format}.{$payload}.***",
            '42',
            '',
        ] as $forged) {
            self::assertNull($cookies->getSigned($this->requestWith("user={$forged}"), 'user'), $forged);
        }
    }

    public function testASealedCookieCannotBeReadOrChanged(): void
    {
        $cookies = new Cookies([$this->key]);
        $header = $this->setOne($cookies, 'cart', 'secret items', sealed: true);

        self::assertStringNotContainsString('secret', $header);
        self::assertStringNotContainsString(sodium_bin2base64('secret items', SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING), $header);
        self::assertSame('secret items', $cookies->getSealed($this->requestWith($header), 'cart'));

        $value = $this->valueOf($header);
        $bytes = sodium_base642bin(substr($value, 3), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $bytes[strlen($bytes) - 1] = chr(ord($bytes[strlen($bytes) - 1]) ^ 1);
        $flipped = 'e1.' . sodium_bin2base64($bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        foreach ([$flipped, 'e1.' . substr($value, 3, 20), 'e1.', 'e1.***', 'secret items'] as $forged) {
            self::assertNull($cookies->getSealed($this->requestWith('cart=' . rawurlencode($forged)), 'cart'), $forged);
        }
    }

    public function testAValueMovedToAnotherCookieIsRefused(): void
    {
        $cookies = new Cookies([$this->key]);
        $signed = $this->valueOf($this->setOne($cookies, 'role', 'guest', signed: true));
        $sealed = $this->valueOf($this->setOne($cookies, 'role', 'guest', sealed: true));

        self::assertNull($cookies->getSigned($this->requestWith("admin={$signed}"), 'admin'));
        self::assertNull($cookies->getSealed($this->requestWith("admin={$sealed}"), 'admin'));
        self::assertNull($cookies->getSealed($this->requestWith("role={$signed}"), 'role'), 'a signed value is not a sealed one');
        self::assertNull($cookies->getSigned($this->requestWith("role={$sealed}"), 'role'), 'a sealed value is not a signed one');
    }

    public function testAnotherKeyIsRefusedAndAnOldKeyStillReadsAfterRotation(): void
    {
        $old = new Cookies([$this->key]);
        $signed = $this->setOne($old, 'a', 'v', signed: true);
        $sealed = $this->setOne($old, 'b', 'w', sealed: true);

        $stranger = new Cookies([Crypto::newKey()]);
        self::assertNull($stranger->getSigned($this->requestWith($signed), 'a'));
        self::assertNull($stranger->getSealed($this->requestWith($sealed), 'b'));
        self::assertNull((new Cookies())->getSigned($this->requestWith($signed), 'a'), 'no key, nothing signed is trusted');

        $newKey = Crypto::newKey();
        $rotated = new Cookies([$newKey, $this->key]);
        self::assertSame('v', $rotated->getSigned($this->requestWith($signed), 'a'));
        self::assertSame('w', $rotated->getSealed($this->requestWith($sealed), 'b'));
        $fresh = $this->setOne($rotated, 'a', 'v2', signed: true);
        self::assertSame('v2', (new Cookies([$newKey]))->getSigned($this->requestWith($fresh), 'a'), 'the first key writes');
    }

    public function testASignedOrSealedCookieExpiresHereNotOnlyInTheBrowser(): void
    {
        $now = new DateTimeImmutable('2026-12-02 12:00:00');
        $then = new Cookies([$this->key], clock: new FrozenClock($now));
        $signed = $this->setOne($then, 'a', 'v', maxAge: 60, signed: true);
        $sealed = $this->setOne($then, 'b', 'w', maxAge: 60, sealed: true);
        $session = $this->setOne($then, 'c', 'x', signed: true);

        $later = new Cookies([$this->key], clock: new FrozenClock($now->modify('+59 seconds')));
        self::assertSame('v', $later->getSigned($this->requestWith($signed), 'a'));
        self::assertSame('w', $later->getSealed($this->requestWith($sealed), 'b'));

        $expired = new Cookies([$this->key], clock: new FrozenClock($now->modify('+60 seconds')));
        self::assertNull($expired->getSigned($this->requestWith($signed), 'a'));
        self::assertNull($expired->getSealed($this->requestWith($sealed), 'b'));
        self::assertSame('x', (new Cookies([$this->key], clock: new FrozenClock($now->modify('+10 years'))))->getSigned($this->requestWith($session), 'c'), 'no maxAge: no expiry of its own');
    }

    public function testWhatCannotBeACookieIsRefusedWithAReason(): void
    {
        $cookies = new Cookies([$this->key]);
        foreach ([
            [static fn() => new Cookies(['short']), 'a cookie key is 32 bytes long'],
            [static fn() => new Cookies(sameSite: 'lax'), 'SameSite is Lax, Strict or None, not "lax"'],
            [static fn() => new Cookies(secure: false, sameSite: 'None'), 'a SameSite=None cookie must be Secure'],
            [static fn() => new Cookies(path: 'app'), 'a cookie path starts with /, not "app"'],
            [fn() => (new Cookies())->setSigned($this->request(), new Response(), 'a', 'b'), 'a signed cookie needs a key'],
            [fn() => (new Cookies())->setSealed($this->request(), new Response(), 'a', 'b'), 'a sealed cookie needs a key'],
            [fn() => $cookies->set($this->request(), new Response(), 'bad name', 'b'), '"bad name" cannot be a cookie'],
            [fn() => $cookies->set($this->request(), new Response(), '', 'b'), 'a cookie needs a name'],
            [fn() => $cookies->set($this->request(), new Response(), 'a', 'b', -1), "a cookie's maxAge is 0 or more seconds, not -1"],
            [fn() => $cookies->set($this->request(), new Response(), 'big', str_repeat('x', 4096)), 'the cookie "big" would be over 4096 bytes'],
            [fn() => $cookies->setSealed($this->request(), new Response(), 'big', str_repeat('x', 3000)), 'the cookie "big" would be over 4096 bytes'],
        ] as [$make, $message]) {
            try {
                $make();
                self::fail("accepted: {$message}");
            } catch (InvalidArgumentException $error) {
                self::assertStringStartsWith($message, $error->getMessage());
            }
        }
        $this->setOne($cookies, 'fits', str_repeat('x', 4000));
    }

    private function setOne(Cookies $cookies, string $name, string $value, string $url = 'http://example.org/', ?int $maxAge = null, bool $signed = false, bool $sealed = false): string
    {
        $response = new Response();
        $request = $this->request($url);
        match (true) {
            $signed => $cookies->setSigned($request, $response, $name, $value, $maxAge),
            $sealed => $cookies->setSealed($request, $response, $name, $value, $maxAge),
            default => $cookies->set($request, $response, $name, $value, $maxAge),
        };
        $cookie = $response->getCookie($name);
        self::assertNotNull($cookie);

        return $cookie->toString();
    }

    private function forgetOne(Cookies $cookies, string $name): string
    {
        $response = new Response();
        $cookies->forget($this->request(), $response, $name);
        $cookie = $response->getCookie($name);
        self::assertNotNull($cookie);

        return $cookie->toString();
    }

    private function valueOf(string $setCookie): string
    {
        return explode(';', explode('=', $setCookie, 2)[1])[0];
    }

    /** A request carrying the cookie of a `Set-Cookie` line (its name=value part), or a raw `Cookie` header. */
    private function requestWith(string $cookie): Request
    {
        return $this->request(cookie: explode(';', $cookie)[0]);
    }

    private function request(string $url = 'http://example.org/', ?string $cookie = null): Request
    {
        return new Request(TestClient::make(), 'GET', Uri::parse($url), $cookie === null ? [] : ['cookie' => $cookie]);
    }
}
