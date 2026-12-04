<?php

declare(strict_types=1);

namespace Raphp\Http\Server\Http2;

/**
 * HPACK (RFC 7541): header blocks decoded and encoded for HTTP/2 (plan P10.6a).
 *
 * Decoding keeps the peer's dynamic table and refuses what an attacker would send: an integer that overflows, a
 * string or a header list over its limit, a table size update past what was allowed or after the block's start, an
 * index out of the tables, Huffman padding longer than 7 bits or not all ones, and EOS inside a string. Encoding uses
 * the static table and literals that are never added to a table: always valid, and nothing for the two sides to keep
 * in step; `set-cookie` and `authorization` are sent "never indexed", so no intermediary compresses them.
 *
 * @internal
 */
final class Hpack
{
    /** @var list<array{string, string}> */
    private static array $static = [];

    /** @var array<string, int> "name\0value" => static index, and "name" => its first index */
    private static array $staticIndex = [];

    /** @var array<int, array<int, int>> code length => code => symbol */
    private static array $decodeTable = [];

    /** @var list<array{int, int}> symbol => [code, length] */
    private static array $codes = [];

    /** @var list<array{string, string}> newest first */
    private array $dynamic = [];

    private int $dynamicSize = 0;

    /** The size the peer last set by an update; at most {@see self::$allowedTableSize}. */
    private int $tableSize;

    /**
     * @param int $allowedTableSize the dynamic table size this side allows (its SETTINGS_HEADER_TABLE_SIZE)
     * @param int $maxHeaderListSize the most a decoded header list may take (names, values and 32 per field)
     */
    public function __construct(private int $allowedTableSize = 4096, private readonly int $maxHeaderListSize = 65_536)
    {
        $this->tableSize = $allowedTableSize;
        if (self::$static === []) {
            self::load();
        }
    }

    /**
     * @return list<array{string, string}> the fields, in order
     *
     * @throws HpackException
     */
    public function decode(string $block): array
    {
        $fields = [];
        $listSize = 0;
        $offset = 0;
        $length = strlen($block);
        $start = true;
        while ($offset < $length) {
            $byte = ord($block[$offset]);
            if (($byte & 0x80) !== 0) {
                [$name, $value] = $this->entry(self::integer($block, $offset, 7));
            } elseif (($byte & 0xE0) === 0x20) {
                if (!$start) {
                    throw new HpackException('a table size update after the first field of a block');
                }
                $size = self::integer($block, $offset, 5);
                if ($size > $this->allowedTableSize) {
                    throw new HpackException("a table size update to {$size}, over the {$this->allowedTableSize} allowed");
                }
                $this->tableSize = $size;
                $this->evict(0);

                continue;
            } else {
                $indexing = ($byte & 0xC0) === 0x40;
                $index = self::integer($block, $offset, $indexing ? 6 : 4);
                $name = $index === 0 ? self::string($block, $offset) : $this->entry($index)[0];
                $value = self::string($block, $offset);
                if ($indexing) {
                    $this->insert($name, $value);
                }
            }
            $start = false;
            $listSize += strlen($name) + strlen($value) + 32;
            if ($listSize > $this->maxHeaderListSize) {
                throw new HpackException("a header list over its limit of {$this->maxHeaderListSize} bytes");
            }
            $fields[] = [$name, $value];
        }

        return $fields;
    }

    /** @param list<array{string, string}> $fields names in lowercase */
    public static function encode(array $fields): string
    {
        if (self::$static === []) {
            self::load();
        }
        $block = '';
        foreach ($fields as [$name, $value]) {
            $exact = self::$staticIndex["{$name}\0{$value}"] ?? null;
            if ($exact !== null) {
                $block .= self::encodeInteger($exact, 7, 0x80);

                continue;
            }
            $named = self::$staticIndex[$name] ?? 0;
            $sensitive = $name === 'set-cookie' || $name === 'authorization' || $name === 'proxy-authorization';
            $block .= self::encodeInteger($named, 4, $sensitive ? 0x10 : 0x00);
            if ($named === 0) {
                $block .= self::encodeString($name);
            }
            $block .= self::encodeString($value);
        }

        return $block;
    }

    /** Lowers the size this side allows (a SETTINGS_HEADER_TABLE_SIZE change); the peer then sends an update. */
    public function allowTableSize(int $size): void
    {
        $this->allowedTableSize = $size;
        $this->tableSize = min($this->tableSize, $size);
        $this->evict(0);
    }

    /** @return array{string, string} */
    private function entry(int $index): array
    {
        if ($index === 0) {
            throw new HpackException('index 0');
        }
        if ($index <= 61) {
            return self::$static[$index - 1] ?? throw new HpackException("index {$index}");
        }

        return $this->dynamic[$index - 62] ?? throw new HpackException("index {$index} is past the tables");
    }

    private function insert(string $name, string $value): void
    {
        $size = strlen($name) + strlen($value) + 32;
        $this->evict($size);
        if ($size > $this->tableSize) {
            return; // larger than the table: the table is emptied and nothing added (RFC 7541 4.4)
        }
        array_unshift($this->dynamic, [$name, $value]);
        $this->dynamicSize += $size;
    }

    /** Evicts the oldest entries until `$room` more bytes fit. */
    private function evict(int $room): void
    {
        while ($this->dynamic !== [] && $this->dynamicSize + $room > $this->tableSize) {
            [$name, $value] = array_pop($this->dynamic);
            $this->dynamicSize -= strlen($name) + strlen($value) + 32;
        }
    }

    /** @throws HpackException */
    private static function integer(string $block, int &$offset, int $prefix): int
    {
        $max = (1 << $prefix) - 1;
        $value = ord($block[$offset++]) & $max;
        if ($value < $max) {
            return $value;
        }
        $shift = 0;
        do {
            if (!isset($block[$offset])) {
                throw new HpackException('a block that ends inside an integer');
            }
            $byte = ord($block[$offset++]);
            $value += ($byte & 0x7F) << $shift;
            $shift += 7;
            if ($shift > 28) {
                throw new HpackException('an integer too large');
            }
        } while (($byte & 0x80) !== 0);

        return $value;
    }

    /** @throws HpackException */
    private static function string(string $block, int &$offset): string
    {
        if (!isset($block[$offset])) {
            throw new HpackException('a block that ends before a string');
        }
        $huffman = (ord($block[$offset]) & 0x80) !== 0;
        $length = self::integer($block, $offset, 7);
        if ($offset + $length > strlen($block)) {
            throw new HpackException('a string longer than the block');
        }
        $raw = substr($block, $offset, $length);
        $offset += $length;

        return $huffman ? self::huffmanDecode($raw) : $raw;
    }

    /** @throws HpackException */
    private static function huffmanDecode(string $data): string
    {
        $out = '';
        $code = 0;
        $bits = 0;
        $length = strlen($data);
        for ($i = 0; $i < $length; $i++) {
            $byte = ord($data[$i]);
            for ($bit = 7; $bit >= 0; $bit--) {
                $code = ($code << 1) | (($byte >> $bit) & 1);
                ++$bits;
                if ($bits >= 5 && isset(self::$decodeTable[$bits][$code])) {
                    $symbol = self::$decodeTable[$bits][$code];
                    if ($symbol === 256) {
                        throw new HpackException('EOS inside a Huffman string');
                    }
                    $out .= chr($symbol & 0xFF);
                    $code = 0;
                    $bits = 0;
                } elseif ($bits > 30) {
                    throw new HpackException('a Huffman code longer than any');
                }
            }
        }
        // what is left must be padding: at most 7 bits, all ones (the start of EOS)
        if ($bits > 7 || $code !== (1 << $bits) - 1) {
            throw new HpackException('Huffman padding that is longer than 7 bits or not all ones');
        }

        return $out;
    }

    private static function encodeInteger(int $value, int $prefix, int $flags): string
    {
        $max = (1 << $prefix) - 1;
        if ($value < $max) {
            return chr(($flags | $value) & 0xFF);
        }
        $out = chr(($flags | $max) & 0xFF);
        $value -= $max;
        while ($value >= 0x80) {
            $out .= chr(($value & 0x7F) | 0x80);
            $value >>= 7;
        }

        return $out . chr($value & 0xFF);
    }

    private static function encodeString(string $value): string
    {
        $huffman = self::huffmanEncode($value);
        if (strlen($huffman) < strlen($value)) {
            return self::encodeInteger(strlen($huffman), 7, 0x80) . $huffman;
        }

        return self::encodeInteger(strlen($value), 7, 0x00) . $value;
    }

    private static function huffmanEncode(string $value): string
    {
        $out = '';
        $buffer = 0;
        $bits = 0;
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            [$code, $codeBits] = self::$codes[ord($value[$i])];
            $buffer = ($buffer << $codeBits) | $code;
            $bits += $codeBits;
            while ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buffer >> $bits) & 0xFF);
            }
            $buffer &= (1 << $bits) - 1;
        }
        if ($bits > 0) {
            $out .= chr((($buffer << (8 - $bits)) | ((1 << (8 - $bits)) - 1)) & 0xFF); // padded with the start of EOS
        }

        return $out;
    }

    private static function load(): void
    {
        /** @var array{static: list<array{string, string}>, huffman: list<array{int, int}>} $tables */
        $tables = require __DIR__ . '/Internal/hpack-tables.php';
        self::$static = $tables['static'];
        foreach (self::$static as $i => [$name, $value]) {
            self::$staticIndex["{$name}\0{$value}"] ??= $i + 1;
            self::$staticIndex[$name] ??= $i + 1;
        }
        self::$codes = $tables['huffman'];
        foreach (self::$codes as $symbol => [$code, $length]) {
            self::$decodeTable[$length][$code] = $symbol;
        }
    }
}
