<?php

declare(strict_types=1);

namespace Raphp\Tests\Filesystem;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Raphp\Filesystem\Path;

/** Path helpers (plan P8.1): normalizing, joining, relative paths, and keeping an untrusted path inside its root. */
final class PathTest extends TestCase
{
    /** @return iterable<array{string, string}> */
    public static function normalized(): iterable
    {
        yield ['/a//b/./c/../d/', '/a/b/d'];
        yield ['/', '/'];
        yield ['//', '/'];
        yield ['/..', '/'];
        yield ['/../a', '/a'];
        yield ['', '.'];
        yield ['.', '.'];
        yield ['./', '.'];
        yield ['a/..', '.'];
        yield ['../a/../b', '../b'];
        yield ['../../a', '../../a'];
        yield ['a/../../b', '../b'];
        yield ['a/b/../../..', '..'];
        yield ['a/./b/', 'a/b'];
        yield ['/a/b/c/../../..', '/'];
        yield ['...', '...'];
        yield ['/a/..b', '/a/..b'];
    }

    #[DataProvider('normalized')]
    public function testNormalize(string $path, string $expected): void
    {
        self::assertSame($expected, Path::normalize($path));
    }

    public function testJoinAndIsAbsolute(): void
    {
        self::assertSame('/srv/app/data/x.json', Path::join('/srv/app', 'data', 'x.json'));
        self::assertSame('/srv/etc', Path::join('/srv', '/etc'), 'a later absolute part does not reset');
        self::assertSame('/srv', Path::join('/srv/app', '..'));
        self::assertSame('a/b', Path::join('a', 'b/'));
        self::assertSame('/x', Path::join('/x'));
        self::assertTrue(Path::isAbsolute('/x'));
        self::assertFalse(Path::isAbsolute('x/y'));
        self::assertFalse(Path::isAbsolute(''));
    }

    public function testRelative(): void
    {
        self::assertSame('../data/x', Path::relative('/srv/app', '/srv/data/x'));
        self::assertSame('.', Path::relative('/srv/app', '/srv/app/'));
        self::assertSame('b/c', Path::relative('/a', '/a/b/c'));
        self::assertSame('../..', Path::relative('/a/b/c', '/a'));
        self::assertSame('a', Path::relative('/', '/a'));
        self::assertSame('../../x', Path::relative('/a/b', '/x'));
        self::assertSame('../y', Path::relative('/a/./x/', '/a/y'));
        foreach ([['a', '/b'], ['/a', 'b']] as [$from, $to]) {
            try {
                Path::relative($from, $to);
                self::fail('took a relative path');
            } catch (InvalidArgumentException) {
            }
        }
    }

    public function testWithinKeepsAPathInsideItsRoot(): void
    {
        self::assertSame('/srv/files/a/b.txt', Path::within('/srv/files', 'a/b.txt'));
        self::assertSame('/srv/files/a/b.txt', Path::within('/srv/files/', '/a/b.txt'), 'a leading slash is relative to the root');
        self::assertSame('/srv/files/b', Path::within('/srv/files', 'a/../b'));
        self::assertSame('/srv/files', Path::within('/srv/files', ''));
        self::assertSame('/srv/files', Path::within('/srv/files', '.'));
        self::assertSame('/srv/files', Path::within('/srv/files', 'a/..'));
        self::assertSame('/x', Path::within('/', 'x'));
        self::assertSame('/', Path::within('/', ''));
        self::assertSame('/srv/files/..x', Path::within('/srv/files', '..x'));

        foreach (['..', '../x', 'a/../../x', '../../etc/passwd', '/../x', "a\0b", '..//', 'a/b/../../..'] as $untrusted) {
            try {
                Path::within('/srv/files', $untrusted);
                self::fail('let ' . json_encode($untrusted) . ' out');
            } catch (InvalidArgumentException $refused) {
                self::assertMatchesRegularExpression('/leaves its root directory|NUL byte/', $refused->getMessage());
            }
        }
        try {
            Path::within('srv', 'x');
            self::fail('took a relative root');
        } catch (InvalidArgumentException $refused) {
            self::assertSame('within() needs an absolute root', $refused->getMessage());
        }
    }
}
