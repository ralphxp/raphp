<?php

declare(strict_types=1);

namespace Raphp\Tests\Http\Server\Http2;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Raphp\Http\Server\Http2\Hpack;
use Raphp\Http\Server\Http2\HpackException;

/**
 * HPACK (plan P10.6a) against the examples of RFC 7541 Appendix C (each sequence decoded on one connection, the
 * dynamic table checked after each), its own encoder, and what an attacker would send.
 */
final class HpackTest extends TestCase
{
    /** @return iterable<string, array{string, int}> */
    public static function sequences(): iterable
    {
        yield 'C.3 requests' => ['requests', 4096];
        yield 'C.4 requests, Huffman' => ['requestsHuffman', 4096];
        yield 'C.5 responses, a 256-byte table' => ['responses', 256];
        yield 'C.6 responses, Huffman, a 256-byte table' => ['responsesHuffman', 256];
    }

    #[DataProvider('sequences')]
    public function testTheRfcsExamplesDecode(string $sequence, int $tableSize): void
    {
        $hpack = new Hpack($tableSize);
        $size = new \ReflectionProperty(Hpack::class, 'dynamicSize');
        foreach (self::vectors()[$sequence] as $i => $example) {
            $fields = $hpack->decode((string) hex2bin($example['hex']));
            self::assertSame($example['fields'], $fields, "{$sequence} #{$i}");
            self::assertSame($example['size'], $size->getValue($hpack), "{$sequence} #{$i}: the dynamic table's size");
        }
    }

    public function testTheEncoderRoundTripsAndUsesHuffmanWhenShorter(): void
    {
        foreach (self::vectors() as $sequence) {
            foreach ($sequence as $example) {
                self::assertSame($example['fields'], (new Hpack())->decode(Hpack::encode($example['fields'])));
            }
        }
        // RFC 7541 C.4.1: ":authority: www.example.com" as a literal with Huffman coding
        self::assertSame('418cf1e3c2e5f23a6ba0ab90f4ff', bin2hex("\x41" . substr(Hpack::encode([[':authority', 'www.example.com']]), 1)));
        self::assertSame('82', bin2hex(Hpack::encode([[':method', 'GET']])), 'an exact static match is one byte');
        $binary = '';
        for ($i = 0; $i < 256; $i++) {
            $binary .= chr($i);
        }
        self::assertSame([['x-bytes', $binary]], (new Hpack())->decode(Hpack::encode([['x-bytes', $binary]])), 'every byte value');
        self::assertSame(0x10, ord(Hpack::encode([['set-cookie', 'a=b']])[0]) & 0xF0, 'set-cookie is never indexed');
        $rare = Hpack::encode([['x-a', "\x00\x01\x02"]]);
        self::assertSame("\x03\x00\x01\x02", substr($rare, -4), 'a value Huffman would lengthen is sent as it is');
    }

    /** @return iterable<string, array{string}> */
    public static function attacks(): iterable
    {
        yield 'an index past the tables' => ['ff00'];
        yield 'index 0' => ['80'];
        yield 'an integer that overflows' => ['ffffffffffff7f'];
        yield 'a block that ends inside an integer' => ['ff80'];
        yield 'a string longer than the block' => ['400a6162'];
        yield 'a last value longer than the block' => ['000161' . '0a6162']; // value of 10 bytes, 2 there
        yield 'a table size update past the allowed' => ['3fe21f']; // 4097
        yield 'a table size update after a field' => ['8220'];
        yield 'Huffman padding of 8 bits' => ['4081' . 'ff' . '00'];
        yield 'Huffman padding that is not all ones' => ['00' . '81' . '00' . '00'];
        yield 'EOS inside a Huffman string' => ['4084' . 'ffffffff' . '00'];
    }

    #[DataProvider('attacks')]
    public function testWhatAnAttackerSendsIsRefused(string $hex): void
    {
        $this->expectException(HpackException::class);
        (new Hpack(4096))->decode((string) hex2bin($hex));
    }

    public function testTheHeaderListIsBounded(): void
    {
        $hpack = new Hpack(4096, maxHeaderListSize: 100);
        $hpack->decode(Hpack::encode([['a', str_repeat('x', 60)]])); // 1 + 60 + 32 = 93: fine
        $this->expectException(HpackException::class);
        $hpack->decode(Hpack::encode([['a', str_repeat('x', 60)], ['b', 'y']])); // 93 + 34: over
    }

    public function testAnEntryLargerThanTheTableEmptiesIt(): void
    {
        $hpack = new Hpack(64);
        $hpack->decode("\x40\x01a\x01b"); // 34 bytes: kept
        $hpack->decode("\x40\x01c" . "\x28" . str_repeat('d', 40)); // 74 bytes: larger than the table
        $size = new \ReflectionProperty(Hpack::class, 'dynamicSize');
        self::assertSame(0, $size->getValue($hpack));
        $this->expectException(HpackException::class);
        $hpack->decode("\xBE"); // index 62: nothing there now
    }

    /** @return array<string, list<array{hex: string, fields: list<array{string, string}>, size: int}>> */
    private static function vectors(): array
    {
        // RFC 7541 C.3 to C.6 as the RFC has them: the hex dumps, the decoded lists, the dynamic table's size after each
        $vectors = json_decode((string) file_get_contents(__DIR__ . '/hpack-vectors.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($vectors);

        /** @var array<string, list<array{hex: string, fields: list<array{string, string}>, size: int}>> $vectors */
        return $vectors;
    }
}
