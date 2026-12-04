<?php

declare(strict_types=1);

namespace Raphp\Dns\Internal;

use Raphp\Async\Cancellation;
use Raphp\Dns\DnsException;
use Raphp\Dns\RecordType;
use Raphp\Socket\Internal\Wait;

/**
 * One question to one nameserver, over UDP, or over TCP when the UDP answer was cut short. Each UDP question has its
 * own socket, connected to the nameserver (so only its datagrams arrive), a random source port and a random id.
 *
 * @internal
 */
final class Exchange
{
    /**
     * @return array{rcode: int, truncated: bool, records: list<\Raphp\Dns\Record>}
     *
     * @throws DnsException when the nameserver cannot be reached or answers wrongly
     * @throws \Raphp\Async\CancelledException when the cancellation (the time for this nameserver) comes first
     */
    public static function ask(string $nameserver, string $name, RecordType $type, Cancellation $cancellation): array
    {
        $answer = self::udp($nameserver, $name, $type, $cancellation);

        return $answer['truncated'] ? self::tcp($nameserver, $name, $type, $cancellation) : $answer;
    }

    /** @return array{rcode: int, truncated: bool, records: list<\Raphp\Dns\Record>} */
    private static function udp(string $nameserver, string $name, RecordType $type, Cancellation $cancellation): array
    {
        $id = random_int(0, 0xFFFF);
        $error = '';
        $socket = @stream_socket_client("udp://{$nameserver}", $code, $error, null, STREAM_CLIENT_CONNECT);
        if ($socket === false) {
            throw new DnsException("cannot reach the nameserver {$nameserver}: {$error}");
        }
        try {
            stream_set_blocking($socket, false);
            if (@fwrite($socket, Message::query($id, $name, $type)) === false) {
                throw new DnsException("cannot send to the nameserver {$nameserver}");
            }
            while (true) {
                $datagram = @fread($socket, 65_535);
                if ($datagram === false) {
                    throw new DnsException("the nameserver {$nameserver} refused the question"); // ICMP port unreachable
                }
                if ($datagram !== '') {
                    $answer = Message::answer($datagram, $id, $name, $type);
                    if ($answer !== null) {
                        return $answer;
                    }

                    continue; // not ours: a late answer to an earlier question, or forged
                }
                Wait::readable($socket, $cancellation);
            }
        } finally {
            fclose($socket);
        }
    }

    /** @return array{rcode: int, truncated: bool, records: list<\Raphp\Dns\Record>} */
    private static function tcp(string $nameserver, string $name, RecordType $type, Cancellation $cancellation): array
    {
        $id = random_int(0, 0xFFFF);
        $error = '';
        $socket = @stream_socket_client("tcp://{$nameserver}", $code, $error, null, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
        if ($socket === false) {
            throw new DnsException("cannot reach the nameserver {$nameserver} over TCP: {$error}");
        }
        try {
            stream_set_blocking($socket, false);
            Wait::writable($socket, $cancellation);
            if (@stream_socket_get_name($socket, true) === false) {
                throw new DnsException("cannot reach the nameserver {$nameserver} over TCP");
            }
            $query = Message::query($id, $name, $type);
            $out = pack('n', strlen($query)) . $query;
            while ($out !== '') {
                $written = @fwrite($socket, $out);
                if ($written === false) {
                    throw new DnsException("the nameserver {$nameserver} closed the TCP connection");
                }
                $out = substr($out, $written);
                if ($out !== '') {
                    Wait::writable($socket, $cancellation);
                }
            }
            $in = '';
            while (strlen($in) < 2 || strlen($in) < 2 + ord($in[0]) * 256 + ord($in[1])) {
                $chunk = @fread($socket, 65_537);
                if ($chunk === false || ($chunk === '' && feof($socket))) {
                    throw new DnsException("the nameserver {$nameserver} closed the TCP connection before its answer");
                }
                if ($chunk === '') {
                    Wait::readable($socket, $cancellation);
                }
                $in .= $chunk;
            }

            return Message::answer(substr($in, 2), $id, $name, $type) ?? throw new DnsException("the nameserver {$nameserver} answered another question over TCP");
        } finally {
            fclose($socket);
        }
    }
}
