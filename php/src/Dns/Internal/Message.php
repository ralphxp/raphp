<?php

declare(strict_types=1);

namespace Raphp\Dns\Internal;

use Raphp\Dns\DnsException;
use Raphp\Dns\Record;
use Raphp\Dns\RecordType;

/**
 * DNS messages (RFC 1035): a query for one name and type, and the parts of an answer the resolver needs. An answer
 * that is malformed, or answers another question, is refused.
 *
 * @internal
 */
final class Message
{
    public const int NOERROR = 0;

    public const int SERVFAIL = 2;

    public const int NXDOMAIN = 3;

    public static function query(int $id, string $name, RecordType $type): string
    {
        $question = '';
        foreach (explode('.', $name) as $label) {
            $length = strlen($label);
            if ($length > 63) {
                throw new DnsException('a part of a name is at most 63 characters');
            }
            $question .= chr($length) . $label;
        }

        return pack('nnnnnn', $id, 0x0100, 1, 0, 0, 0) . $question . "\0" . pack('nn', $type->value, 1);
    }

    /**
     * @return array{rcode: int, truncated: bool, records: list<Record>}|null null when it is not the answer to this
     *                                                                        query (another id or question): ignore it
     *
     * @throws DnsException when it is malformed
     */
    public static function answer(string $message, int $id, string $name, RecordType $type): ?array
    {
        if (strlen($message) < 12) {
            throw new DnsException('a DNS answer shorter than its header');
        }
        /** @var array{id: int, flags: int, qd: int, an: int} $header */
        $header = unpack('nid/nflags/nqd/nan', $message);
        if ($header['id'] !== $id || ($header['flags'] & 0x8000) === 0 || $header['qd'] !== 1) {
            return null;
        }
        $offset = 12;
        $asked = self::name($message, $offset);
        $fields = self::unpack('ntype/nclass', $message, $offset, 4);
        if (strcasecmp($asked, $name) !== 0 || $fields['type'] !== $type->value) {
            return null;
        }
        $records = [];
        for ($i = 0; $i < $header['an']; $i++) {
            self::name($message, $offset);
            $fields = self::unpack('ntype/nclass/Nttl/nlength', $message, $offset, 10);
            $data = substr($message, $offset, $fields['length']);
            if (strlen($data) !== $fields['length']) {
                throw new DnsException('a DNS answer cut off inside a record');
            }
            $offset += $fields['length'];
            // CNAME records lead to the address records that follow them: only the addresses are kept.
            if ($fields['type'] === $type->value && $fields['class'] === 1 && strlen($data) === ($type === RecordType::A ? 4 : 16)) {
                $records[] = new Record((string) inet_ntop($data), $type, min($fields['ttl'] & 0x7FFFFFFF, 86_400));
            }
        }

        return ['rcode' => $header['flags'] & 0x000F, 'truncated' => ($header['flags'] & 0x0200) !== 0, 'records' => $records];
    }

    /** A name at the offset, its compression pointers followed; the offset moves past it. */
    private static function name(string $message, int &$offset): string
    {
        $labels = [];
        $position = $offset;
        $jumped = false;
        for ($jumps = 0; $jumps < 64; $jumps++) {
            if (!isset($message[$position])) {
                throw new DnsException('a DNS answer cut off inside a name');
            }
            $length = ord($message[$position]);
            if ($length === 0) {
                if (!$jumped) {
                    $offset = $position + 1;
                }

                return implode('.', $labels);
            }
            if (($length & 0xC0) === 0xC0) {
                if (!isset($message[$position + 1])) {
                    throw new DnsException('a DNS answer cut off inside a name');
                }
                if (!$jumped) {
                    $offset = $position + 2;
                }
                $jumped = true;
                $position = (($length & 0x3F) << 8) | ord($message[$position + 1]);

                continue;
            }
            $label = substr($message, $position + 1, $length);
            if (strlen($label) !== $length) {
                throw new DnsException('a DNS answer cut off inside a name');
            }
            $labels[] = $label;
            $position += $length + 1;
        }

        throw new DnsException('a DNS answer whose name points in a loop');
    }

    /** @return array<string, int> */
    private static function unpack(string $format, string $message, int &$offset, int $size): array
    {
        if (strlen($message) < $offset + $size) {
            throw new DnsException('a DNS answer cut off inside a record');
        }
        /** @var array<string, int> $fields */
        $fields = unpack($format, $message, $offset);
        $offset += $size;

        return $fields;
    }
}
