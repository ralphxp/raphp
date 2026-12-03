<?php

declare(strict_types=1);

namespace Raphp\Network;

use Amp\Dns\DnsException;
use Amp\Dns\DnsRecord;

use function Amp\Dns\dnsResolver;

use Amp\Socket\BindContext;

use function Amp\Socket\bindUdpSocket;

use Amp\Socket\ClientTlsContext;

use function Amp\Socket\connect;

use Amp\Socket\ConnectContext;

use function Amp\Socket\listen;

use Amp\Socket\ServerSocket;
use Amp\Socket\ServerTlsContext;
use Amp\Socket\Socket;
use Amp\Socket\SocketException;
use Amp\Socket\UdpSocket;
use League\Uri\UriString;
use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Async\CompositeCancellation;
use Raphp\Async\NullCancellation;
use Raphp\Async\TimeoutCancellation;
use Raphp\Error\Text;

/**
 * {@see Network} over amphp/socket. What it adds: addresses checked before anything is tried, one exception type that
 * names the address, a connect timeout by default (the TLS handshake included), and TCP_NODELAY on TCP connections and listeners (without it a small
 * write can wait about 40 ms for the peer's delayed ACK: F77).
 *
 * Every socket it makes stays out of the workers the master starts: the spawner marks every descriptor close-on-exec
 * just before it starts one (D51), and a test checks it for an open listener and connection.
 */
final readonly class AmpNetwork implements Network
{
    public function __construct()
    {
        Dns::install();   // names resolved without ever blocking (F87)
    }

    public function connect(string $uri, float $timeout = 10.0, ?Cancellation $cancellation = null, ?ClientTlsContext $tls = null): Socket
    {
        self::check($uri, ['tcp', 'unix']);
        if (!is_finite($timeout) || $timeout <= 0) {
            throw new NetworkException('a connect timeout must be a positive number of seconds');
        }
        $deadline = hrtime(true) + (int) ($timeout * 1e9);

        try {
            $context = (new ConnectContext())->withConnectTimeout($timeout);
            // TCP_NODELAY: without it a small write can wait for the peer's delayed ACK, about 40 ms on Linux (F77).
            $context = str_starts_with($uri, 'tcp://') ? $context->withTcpNoDelay() : $context;
            if ($tls !== null) {
                $context = $context->withTlsContext(self::named($tls, $uri));
            }
            $socket = connect($uri, $context, $cancellation);
        } catch (SocketException $error) {
            throw new NetworkException('cannot connect to ' . self::shown($uri) . ': ' . $error->getMessage(), 0, $error);
        }
        if ($tls === null) {
            return $socket;
        }

        // Amp's own connectTls() gives the handshake no time limit: a peer that accepts and stays silent would hold the
        // caller for ever. The handshake gets what is left of the timeout.
        $left = max(0.001, ($deadline - hrtime(true)) / 1e9);
        try {
            $socket->setupTls(new CompositeCancellation(new TimeoutCancellation($left), $cancellation ?? new NullCancellation()));

            return $socket;
        } catch (CancelledException $cancelled) {
            $socket->close();
            if ($cancellation?->isRequested() === true) {
                throw $cancelled;
            }

            throw new NetworkException('cannot connect to ' . self::shown($uri) . ": the TLS handshake took longer than {$timeout} s", 0, $cancelled);
        } catch (SocketException $error) {
            $socket->close();

            throw new NetworkException('cannot connect to ' . self::shown($uri) . ': the TLS handshake failed: ' . $error->getMessage(), 0, $error);
        }
    }

    public function listen(string $uri, int $backlog = 128, ?ServerTlsContext $tls = null): ServerSocket
    {
        self::check($uri, ['tcp', 'unix']);
        if ($backlog < 1) {
            throw new NetworkException('a backlog is at least 1');
        }

        try {
            $context = (new BindContext())->withBacklog($backlog);
            $context = str_starts_with($uri, 'tcp://') ? $context->withTcpNoDelay() : $context;

            return listen($uri, $tls === null ? $context : $context->withTlsContext($tls));
        } catch (SocketException $error) {
            throw new NetworkException('cannot listen on ' . self::shown($uri) . ': ' . $error->getMessage(), 0, $error);
        }
    }

    public function resolve(string $name, float $timeout = 10.0, ?Cancellation $cancellation = null): array
    {
        if (!is_finite($timeout) || $timeout <= 0) {
            throw new NetworkException('a resolve timeout must be a positive number of seconds');
        }
        $shown = '"' . Text::truncate(addcslashes($name, "\0..\37\177\""), 200) . '"';
        $deadline = new TimeoutCancellation($timeout);
        try {
            $records = dnsResolver()->resolve($name, null, new CompositeCancellation($deadline, $cancellation ?? new NullCancellation()));
        } catch (CancelledException|DnsException $error) {
            // Amp reports a cancelled lookup either way: as a CancelledException, or inside a DnsException ("all query
            // attempts failed: the operation was cancelled"). Which cancellation fired tells them apart.
            $cancellation?->throwIfRequested();
            if ($deadline->isRequested()) {
                throw new NetworkException("cannot resolve {$shown}: no answer within {$timeout} s", 0, $error);
            }

            throw new NetworkException("cannot resolve {$shown}: " . $error->getMessage(), 0, $error);
        }
        // Amp gives at least one record or throws (MissingDnsRecordException, a DnsException).
        return array_map(static fn(DnsRecord $record): string => $record->getValue(), $records);
    }

    public function bindUdp(string $uri): UdpSocket
    {
        self::check($uri, ['udp']);

        try {
            return bindUdpSocket($uri);
        } catch (SocketException $error) {
            throw new NetworkException('cannot bind ' . self::shown($uri) . ': ' . $error->getMessage(), 0, $error);
        }
    }

    /** The context with the name to verify: its own, or else the host of a `tcp://` address (brackets of IPv6 off). */
    private static function named(ClientTlsContext $tls, string $uri): ClientTlsContext
    {
        if (($tls->getPeerName() ?? '') !== '' || !str_starts_with($uri, 'tcp://')) {
            return $tls;
        }

        return $tls->withPeerName(trim(UriString::parse($uri)['host'] ?? '', '[]'));
    }

    /**
     * @param list<string> $schemes
     *
     * @throws NetworkException
     */
    private static function check(string $uri, array $schemes): void
    {
        $scheme = strstr($uri, '://', true);
        if ($scheme === false || !in_array($scheme, $schemes, true)) {
            throw new NetworkException(self::shown($uri) . ' is not an address here: it starts with ' . implode('://, ', $schemes) . '://');
        }
        $rest = substr($uri, strlen($scheme) + 3);
        if ($scheme === 'unix') {
            if ($rest === '' || $rest[0] !== '/' || strlen($rest) > 107) {
                throw new NetworkException(self::shown($uri) . ' needs an absolute path of at most 107 bytes (unix:///path)');
            }

            return;
        }
        if (preg_match('/\A(\[[0-9a-fA-F:.]+\]|[^\s:\/\[\]]+):(\d{1,5})\z/', $rest, $match) !== 1 || (int) $match[2] > 65535) {
            throw new NetworkException(self::shown($uri) . " needs a host and a port ({$scheme}://host:port)");
        }
    }

    /** An address as it may appear in a message: control characters escaped, at most 200 bytes. */
    private static function shown(string $uri): string
    {
        return '"' . Text::truncate(addcslashes($uri, "\0..\37\177\""), 200) . '"';
    }
}
