<?php

declare(strict_types=1);

namespace Raphp\Tests\Http;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Raphp\Http\Url;

/** URL helpers (plan P8.1): resolving references, setting query parameters, origins. */
final class UrlTest extends TestCase
{
    public function testResolve(): void
    {
        $base = 'https://a.example/x/y?q=1#f';
        self::assertSame('https://a.example/z?q', Url::resolve($base, '../z?q'));
        self::assertSame('https://a.example/x/z', Url::resolve($base, 'z'));
        self::assertSame('https://a.example/root', Url::resolve($base, '/root'));
        self::assertSame('https://a.example/x/y?q=1#g', Url::resolve($base, '#g'));
        self::assertSame('https://other.example/p', Url::resolve($base, '//other.example/p'));
        self::assertSame('http://b.example/', Url::resolve($base, 'http://b.example/'));
        self::assertSame('https://a.example/x/y?r=2', Url::resolve($base, '?r=2'));
    }

    public function testWithQuery(): void
    {
        self::assertSame('https://a.example/p?a=x%20y&c=1#f', Url::withQuery('https://a.example/p?a=1&b=2&a=3#f', ['a' => 'x y', 'c' => true, 'b' => null]));
        self::assertSame('https://a.example?q=%C3%BC%26%3D', Url::withQuery('https://a.example', ['q' => 'ü&=']));
        self::assertSame('https://a.example/?keep=1&n=5&f=0.5&off=0', Url::withQuery('https://a.example/?keep=1', ['n' => 5, 'f' => 0.5, 'off' => false]));
        self::assertSame('https://a.example/', Url::withQuery('https://a.example/?gone=1', ['gone' => null]));
        self::assertSame('https://a.example/?a=1', Url::withQuery('https://a.example/?a=1', []));
    }

    public function testWithQueryEncodesNamesAndKeepsNamesWithoutValues(): void
    {
        self::assertSame('https://a.example/?flag&a%20b=1&x%26y=2', Url::withQuery('https://a.example/?flag&a%20b=0', ['a b' => 1, 'x&y' => 2]));
    }

    public function testOrigin(): void
    {
        self::assertSame('http://localhost:8080', Url::origin('HTTP://Localhost:8080/x?y'));
        self::assertSame('https://e.org', Url::origin('https://e.org:443/'));
        self::assertSame('wss://e.org:8443', Url::origin('wss://e.org:8443/feed'));
        self::assertNull(Url::origin('file:///etc/hosts'));
    }

    public function testAnInvalidUrlIsAnInvalidArgument(): void
    {
        foreach ([static fn() => Url::origin("ht tp://x"), static fn() => Url::resolve("http://[::1/", "x"), static fn() => Url::resolve("https://a.example/", "ht tp://x"), static fn() => Url::withQuery("http://[::1/", [])] as $call) {
            try {
                $call();
                self::fail('took an invalid URL');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('is not a valid URL', $error->getMessage());
            }
        }
    }
}
