<?php

declare(strict_types=1);

namespace Raphp\Tests\Http\Cookie;

use PHPUnit\Framework\TestCase;
use Raphp\Http\Cookie\CookieAttributes;
use Raphp\Http\Cookie\InvalidCookieException;
use Raphp\Http\Cookie\RequestCookie;
use Raphp\Http\Cookie\ResponseCookie;

/** Raphp's own cookie classes (plan P10.11): the RFC 6265 syntax, the attributes and the `set-cookie` line. */
final class CookieTest extends TestCase
{
    public function testARequestCookie(): void
    {
        $cookie = new RequestCookie('session', 'abc-123');
        self::assertSame(['session', 'abc-123', 'session=abc-123', 'session=abc-123'], [$cookie->getName(), $cookie->getValue(), $cookie->toString(), (string) $cookie]);
        self::assertSame('', (new RequestCookie('empty'))->getValue());
    }

    public function testASetCookieLineWithEveryAttribute(): void
    {
        $attributes = CookieAttributes::default()
            ->withPath('/app')
            ->withDomain('example.org')
            ->withMaxAge(60)
            ->withExpiry(new \DateTime('2026-12-05 08:09:10', new \DateTimeZone('Africa/Lagos')))
            ->withSecure()
            ->withSameSite('strict');
        $cookie = new ResponseCookie('id', 'v', $attributes);

        self::assertSame('id=v; Expires=Sat, 05 Dec 2026 07:09:10 GMT; Max-Age=60; Path=/app; Domain=example.org; Secure; HttpOnly; SameSite=Strict', $cookie->toString());
        self::assertSame($cookie->toString(), (string) $cookie);
        self::assertSame(['/app', 'example.org', 60, true, true, 'Strict'], [$attributes->getPath(), $attributes->getDomain(), $attributes->getMaxAge(), $attributes->isSecure(), $attributes->isHttpOnly(), $attributes->getSameSite()]);
        self::assertSame(1796454550, $attributes->getExpiry()?->getTimestamp());
        self::assertSame($attributes, $cookie->getAttributes());
        self::assertSame(['id', 'v'], [$cookie->getName(), $cookie->getValue()]);
    }

    public function testDefaultsAndTakingAttributesAway(): void
    {
        self::assertSame('a=1; HttpOnly', (new ResponseCookie('a', '1'))->toString(), 'HttpOnly by default');
        self::assertSame('a=', (new ResponseCookie('a', '', CookieAttributes::empty()))->toString());
        self::assertSame('a=1; Max-Age=0', (new ResponseCookie('a', '1', CookieAttributes::empty()->withMaxAge(0)))->toString(), 'a zero is written');

        $full = CookieAttributes::empty()->withMaxAge(5)->withExpiry(new \DateTimeImmutable('@0'))->withSecure()->withHttpOnly()->withSameSite('LAX');
        self::assertSame('; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=5; Secure; HttpOnly; SameSite=Lax', (string) $full);
        $none = $full->withoutMaxAge()->withoutExpiry()->withoutSecure()->withoutHttpOnly()->withoutSameSite();
        self::assertSame('', $none->toString());
        self::assertSame([null, null, false, false, null], [$none->getMaxAge(), $none->getExpiry(), $none->isSecure(), $none->isHttpOnly(), $none->getSameSite()]);
        self::assertSame('; Max-Age=5; Secure; HttpOnly; SameSite=Lax', $full->withoutExpiry()->toString(), 'a copy: the original is unchanged');
        self::assertSame('None', CookieAttributes::empty()->withSameSite('none')->getSameSite());
    }

    public function testWithValueAndWithAttributesMakeCopies(): void
    {
        $cookie = new ResponseCookie('a', '1');
        self::assertSame('a=2; HttpOnly', $cookie->withValue('2')->toString());
        self::assertSame('a=1; Secure', $cookie->withAttributes(CookieAttributes::empty()->withSecure())->toString());
        self::assertSame('a=1; HttpOnly', $cookie->toString());
        $this->expectException(InvalidCookieException::class);
        $cookie->withValue('a b');
    }

    /** @return iterable<string, array{\Closure(): mixed}> */
    public static function invalid(): iterable
    {
        yield 'empty name' => [static fn(): RequestCookie => new RequestCookie('')];
        yield 'space in a name' => [static fn(): RequestCookie => new RequestCookie('a b', 'v')];
        yield 'equals in a name' => [static fn(): ResponseCookie => new ResponseCookie('a=b', 'v')];
        yield 'semicolon in a value' => [static fn(): RequestCookie => new RequestCookie('a', 'x;y')];
        yield 'quote in a value' => [static fn(): ResponseCookie => new ResponseCookie('a', 'x"y')];
        yield 'comma in a value' => [static fn(): ResponseCookie => new ResponseCookie('a', 'x,y')];
        yield 'backslash in a value' => [static fn(): ResponseCookie => new ResponseCookie('a', 'x\\y')];
        yield 'a line break after a value' => [static fn(): RequestCookie => new RequestCookie('a', "x\n")];
        yield 'a line break in a value' => [static fn(): ResponseCookie => new ResponseCookie('a', "x\r\nSet-Cookie: evil=1")];
        yield 'a line break after a name' => [static fn(): ResponseCookie => new ResponseCookie("a\n")];
        yield 'an unknown SameSite' => [static fn(): CookieAttributes => CookieAttributes::default()->withSameSite('sometimes')];
        yield 'a semicolon in a path' => [static fn(): CookieAttributes => CookieAttributes::default()->withPath('/; Domain=evil.example')];
        yield 'a line break in a domain' => [static fn(): CookieAttributes => CookieAttributes::default()->withDomain("a\r\nb")];
    }

    /** @param \Closure(): mixed $make */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid')]
    public function testWhatCannotBeACookie(\Closure $make): void
    {
        $this->expectException(InvalidCookieException::class);
        $make();
    }

    public function testEveryTokenCharacterIsAllowedInAName(): void
    {
        self::assertSame("!#$%&'*+-.^_`|~09AZaz", (new RequestCookie("!#$%&'*+-.^_`|~09AZaz"))->getName());
        self::assertSame('!#+-:<[]~', (new RequestCookie('a', '!#+-:<[]~'))->getValue());
    }
}
