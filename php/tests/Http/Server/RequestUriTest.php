<?php

declare(strict_types=1);

namespace Raphp\Tests\Http\Server;

use PHPUnit\Framework\TestCase;
use Raphp\Http\Server\Internal\RequestUri;

/** The PSR-7 URI the server builds from a request's parts (plan P10.4f). */
final class RequestUriTest extends TestCase
{
    public function testFromATargetAndAHost(): void
    {
        $uri = RequestUri::fromTarget('http', 'Example.ORG:8080', '/a/b?x=1&y=2');
        self::assertNotNull($uri);
        self::assertSame(['http', 'example.org', 8080, '/a/b', 'x=1&y=2', ''], [$uri->getScheme(), $uri->getHost(), $uri->getPort(), $uri->getPath(), $uri->getQuery(), $uri->getFragment()]);
        self::assertSame('example.org:8080', $uri->getAuthority());
        self::assertSame('http://example.org:8080/a/b?x=1&y=2', (string) $uri);

        self::assertNull(RequestUri::fromTarget('https', 'example.org:443', '/')?->getPort(), 'the scheme\'s own port is left out');
        self::assertNull(RequestUri::fromTarget('http', 'example.org:80', '/')?->getPort());
        self::assertSame(443, RequestUri::fromTarget('http', 'example.org:443', '/')?->getPort());
        self::assertSame('[::1]', RequestUri::fromTarget('http', '[::1]:8000', '/')?->getHost());
        self::assertSame('/', RequestUri::fromTarget('http', 'a', '/?')?->getPath());
    }

    public function testWhatIsNotAHostOrATargetIsRefused(): void
    {
        foreach (['', ':80', 'a b', 'a:99999', 'a:x', 'a/b', "a\r\nb", '[::1'] as $host) {
            self::assertNull(RequestUri::fromTarget('http', $host, '/'), addcslashes($host, "\r\n"));
        }
        self::assertNull(RequestUri::fromTarget('http', 'a', '/page#part'), 'a fragment is never sent to a server');
    }

    public function testChangedCopies(): void
    {
        $uri = RequestUri::fromTarget('http', 'a.test', '/p?q');
        self::assertNotNull($uri);
        $changed = $uri->withScheme('HTTPS')->withHost('B.test')->withPort(8443)->withPath('/other')->withQuery('?n=1')->withFragment('#f')->withUserInfo('u', 'p');

        self::assertSame('https://u:p@b.test:8443/other?n=1#f', (string) $changed);
        self::assertSame('http://a.test/p?q', (string) $uri, 'the original is unchanged');
        self::assertSame('u', $uri->withUserInfo('u')->getUserInfo());
        $this->expectException(\InvalidArgumentException::class);
        $uri->withPort(70000);
    }
}
