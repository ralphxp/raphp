<?php

declare(strict_types=1);

namespace Raphp\Tests\Http;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Raphp\Http\Uri;

final class UriTest extends TestCase
{
    /** @return iterable<string, array{string, string}> RFC 3986 section 5.4, against `http://a/b/c/d;p?q` */
    public static function rfcExamples(): iterable
    {
        $examples = [
            'g:h' => 'g:h', 'g' => 'http://a/b/c/g', './g' => 'http://a/b/c/g', 'g/' => 'http://a/b/c/g/', '/g' => 'http://a/g',
            '//g' => 'http://g', '?y' => 'http://a/b/c/d;p?y', 'g?y' => 'http://a/b/c/g?y', '#s' => 'http://a/b/c/d;p?q#s',
            'g#s' => 'http://a/b/c/g#s', 'g?y#s' => 'http://a/b/c/g?y#s', ';x' => 'http://a/b/c/;x', 'g;x' => 'http://a/b/c/g;x',
            'g;x?y#s' => 'http://a/b/c/g;x?y#s', '' => 'http://a/b/c/d;p?q', '.' => 'http://a/b/c/', './' => 'http://a/b/c/',
            '..' => 'http://a/b/', '../' => 'http://a/b/', '../g' => 'http://a/b/g', '../..' => 'http://a/', '../../' => 'http://a/',
            '../../g' => 'http://a/g',
            // abnormal (5.4.2)
            '../../../g' => 'http://a/g', '../../../../g' => 'http://a/g', '/./g' => 'http://a/g', '/../g' => 'http://a/g',
            'g.' => 'http://a/b/c/g.', '.g' => 'http://a/b/c/.g', 'g..' => 'http://a/b/c/g..', '..g' => 'http://a/b/c/..g',
            './../g' => 'http://a/b/g', './g/.' => 'http://a/b/c/g/', 'g/./h' => 'http://a/b/c/g/h', 'g/../h' => 'http://a/b/c/h',
            'g;x=1/./y' => 'http://a/b/c/g;x=1/y', 'g;x=1/../y' => 'http://a/b/c/y', 'g?y/./x' => 'http://a/b/c/g?y/./x',
            'g?y/../x' => 'http://a/b/c/g?y/../x', 'g#s/./x' => 'http://a/b/c/g#s/./x', 'g#s/../x' => 'http://a/b/c/g#s/../x',
            'http:g' => 'http:g',
        ];
        foreach ($examples as $reference => $target) {
            yield "\"{$reference}\"" => [$reference, $target];
        }
    }

    #[DataProvider('rfcExamples')]
    public function testReferencesResolveAsTheRfcSays(string $reference, string $target): void
    {
        self::assertSame($target, (string) Uri::parse('http://a/b/c/d;p?q')->resolve($reference));
    }

    public function testItsPartsAreReadAsPsr7HasThem(): void
    {
        $uri = Uri::parse('HTTPS://user:pw@Example.ORG:443/a%20b/?x=1&y#top');

        self::assertSame(['https', 'user:pw@example.org', 'user:pw', 'example.org', null, '/a%20b/', 'x=1&y', 'top'], [
            $uri->getScheme(), $uri->getAuthority(), $uri->getUserInfo(), $uri->getHost(), $uri->getPort(), $uri->getPath(), $uri->getQuery(), $uri->getFragment(),
        ]);
        self::assertSame('https://user:pw@example.org/a%20b/?x=1&y#top', (string) $uri);
        self::assertSame(8080, Uri::parse('http://[::1]:8080')->getPort());
        self::assertSame('[::1]', Uri::parse('http://[::1]:8080')->getHost());
        self::assertSame('mailto:a@b.example', (string) Uri::parse('mailto:a@b.example'));
        self::assertSame('file:///etc/hosts', (string) Uri::parse('file:///etc/hosts'));
        self::assertSame('http://h?', (string) Uri::parse('http://h?'));
        self::assertSame('', Uri::parse('http://h?')->getQuery());
        self::assertSame('', Uri::parse('/p')->getAuthority());
    }

    public function testAResolvedPathAlwaysStartsWithASlashUnderAnAuthority(): void
    {
        self::assertSame('/g', Uri::parse('http://a')->resolve('g')->getPath());
        self::assertSame('/g', Uri::parse('http://a/b')->resolve('../../g')->getPath());
        self::assertSame('/', Uri::parse('http://a/b/c')->resolve('/..')->getPath());
    }

    public function testWithMethodsReturnChangedCopies(): void
    {
        $uri = Uri::parse('http://a.example/p?q#f');
        $changed = $uri->withScheme('HTTPS')->withUserInfo('u', 'p')->withHost('B.example')->withPort(8443)->withPath('x')->withQuery('?r=1')->withFragment('#g');

        self::assertSame('http://a.example/p?q#f', (string) $uri);
        self::assertSame('https://u:p@b.example:8443/x?r=1#g', (string) $changed);
        self::assertSame('http://a.example/p', (string) $uri->withQuery('')->withFragment(''));
        self::assertSame('http://a.example/p?q#f', (string) $uri->withUserInfo(''));
        self::assertSame('http://u@a.example/p?q#f', (string) $uri->withUserInfo('u'));
        self::assertSame('http://a.example/p?q#f', (string) $uri->withUserInfo('', 'secret'));
        self::assertNull($uri->withPort(80)->getPort());
        self::assertSame('http://a.example/p?q#f', (string) $uri->withPort(80));
    }

    public function testTheOriginIsSchemeHostAndAPortThatIsNotTheDefault(): void
    {
        self::assertSame('http://localhost:8080', Uri::parse('HTTP://Localhost:8080/x?y')->getOrigin());
        self::assertSame('https://e.org', Uri::parse('https://e.org:443/')->getOrigin());
        self::assertSame('wss://e.org:8443', Uri::parse('wss://e.org:8443/feed')->getOrigin());
        self::assertSame('ws://e.org', Uri::parse('ws://e.org:80')->getOrigin());
        self::assertNull(Uri::parse('file:///etc/hosts')->getOrigin());
        self::assertNull(Uri::parse('/relative')->getOrigin());
    }

    /** @return iterable<string, array{string}> */
    public static function invalid(): iterable
    {
        yield 'a space' => ['http://a b/'];
        yield 'a control character' => ["http://a/\x01"];
        yield 'a scheme with a space' => ['ht tp://x'];
        yield 'a scheme starting with a digit' => ['1http://x'];
        yield 'an unclosed IP literal' => ['http://[::1/'];
        yield 'an IP literal that is not one' => ['http://[nope]/'];
        yield 'a port over 65535' => ['http://a:65536/'];
        yield 'a port that is not a number' => ['http://a:8x/'];
        yield 'a bad escape' => ['http://a/%zz'];
        yield 'a bad escape in the query' => ['http://a/?%4'];
        yield 'a bracket in the host' => ['http://a]/'];
        yield 'a bad character in the user' => ['http://a"b@h/'];
    }

    #[DataProvider('invalid')]
    public function testInvalidUrisAreRefused(string $uri): void
    {
        $this->expectException(InvalidArgumentException::class);
        Uri::parse($uri);
    }
}
