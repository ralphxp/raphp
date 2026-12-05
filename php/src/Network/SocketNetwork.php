<?php

declare(strict_types=1);

namespace Raphp\Network;

use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Async\CompositeCancellation;
use Raphp\Async\NullCancellation;
use Raphp\Async\TimeoutCancellation;
use Raphp\Dns\DnsException;
use Raphp\Dns\Record;
use Raphp\Dns\Resolver;
use Raphp\Error\Text;
use Raphp\Http\Uri;
use Raphp\Socket\ClientTlsContext;
use Raphp\Socket\Internal\Wait;
use Raphp\Socket\ResourceServerSocket;
use Raphp\Socket\ResourceSocket;
use Raphp\Socket\ResourceUdpSocket;
use Raphp\Socket\ServerSocket;
use Raphp\Socket\ServerTlsContext;
use Raphp\Socket\Socket;
use Raphp\Socket\SocketException;
use Raphp\Socket\UdpSocket;

/**
 * {@see Network} over PHP's stream sockets (plan P10.3b; until then over amphp/socket). What it adds: addresses checked before anything is tried, one exception type that
 * names the address, a connect timeout by default (the TLS handshake included), and TCP_NODELAY on TCP connections and listeners (without it a small
 * write can wait about 40 ms for the peer's delayed ACK: F77).
 *
 * Every socket it makes stays out of the workers the master starts: the spawner marks every descriptor close-on-exec
 * just before it starts one (D51), and a test checks it for an open listener and connection.
 */
final class SocketNetwork implements Network
{
    private Resolver $resolver;

    /** @param ?Resolver $resolver the one to resolve names with; the event loop's shared one by default ({@see Dns}) */
    public function __construct(?Resolver $resolver = null)
    {
        $this->resolver = $resolver ?? Dns::resolver();
    }

    public function connect(string $uri, float $timeout = 10.0, ?Cancellation $cancellation = null, ?ClientTlsContext $tls = null): Socket
    {
        self::check($uri, ['tcp', 'unix']);
        if (!is_finite($timeout) || $timeout <= 0) {
            throw new NetworkException('a connect timeout must be a positive number of seconds');
        }
        $deadline = new TimeoutCancellation($timeout);
        $until = new CompositeCancellation($deadline, $cancellation ?? new NullCancellation());
        try {
            $resource = $this->open($uri, $timeout, $until);
            $socket = new ResourceSocket($resource, $tls === null ? null : self::named($tls, $uri));
            if ($tls !== null) {
                try {
                    $socket->setupTls($until);
                } catch (SocketException $error) {
                    $socket->close();

                    throw new NetworkException('cannot connect to ' . self::shown($uri) . ': the TLS handshake failed: ' . $error->getMessage(), 0, $error);
                } catch (CancelledException $cancelled) {
                    $socket->close();
                    $cancellation?->throwIfRequested();

                    throw new NetworkException('cannot connect to ' . self::shown($uri) . ": the TLS handshake took longer than {$timeout} s", 0, $cancelled);
                }
            }

            return $socket;
        } catch (CancelledException $cancelled) {
            $cancellation?->throwIfRequested();

            throw new NetworkException('cannot connect to ' . self::shown($uri) . ": no connection within {$timeout} s" . ($tls === null ? '' : ', the TLS handshake included'), 0, $cancelled);
        }
    }

    public function listen(string $uri, int $backlog = 128, ?ServerTlsContext $tls = null, bool $reusePort = false): ServerSocket
    {
        self::check($uri, ['tcp', 'unix']);
        if ($backlog < 1) {
            throw new NetworkException('a backlog is at least 1');
        }
        $options = ['socket' => ['backlog' => $backlog]];
        if (str_starts_with($uri, 'tcp://')) {
            $options['socket']['tcp_nodelay'] = true;
            if ($reusePort) {
                $options['socket']['so_reuseport'] = true;
            }
        } elseif ($reusePort) {
            throw new NetworkException('a Unix socket cannot be shared by reusePort: pass the listener to the processes instead');
        }
        if (PHP_OS_FAMILY === 'Windows' && str_starts_with($uri, 'tcp://') && !$reusePort) {
            return new ResourceServerSocket($this->exclusiveListener($uri, $backlog), $tls);
        }
        $error = '';
        $resource = @stream_socket_server($uri, $code, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create($options));
        if ($resource === false) {
            throw new NetworkException('cannot listen on ' . self::shown($uri) . ': ' . ($error !== '' ? $error : 'refused by the system'));
        }

        return new ResourceServerSocket($resource, $tls);
    }

    /**
     * A TCP listener no other socket can bind to as well (Windows, F131). PHP's `stream_socket_server()` sets
     * `SO_REUSEADDR`, which on Windows lets a second socket bind the same port and take its connections; Linux and
     * macOS refuse that bind. Made with ext-sockets so that `SO_EXCLUSIVEADDRUSE` can be set, then handed back as a
     * stream like any other listener.
     *
     * @return resource
     *
     * @throws NetworkException
     */
    private function exclusiveListener(string $uri, int $backlog)
    {
        $parts = parse_url($uri);
        $host = trim($parts['host'] ?? '', '[]');
        $port = $parts['port'] ?? null;
        if ($host === '' || !\is_int($port)) {
            throw new NetworkException('cannot listen on ' . self::shown($uri) . ': it needs a host and a port');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            $host = $this->resolve($host)[0];
        }
        $socket = @socket_create(str_contains($host, ':') ? AF_INET6 : AF_INET, SOCK_STREAM, SOL_TCP);
        if ($socket === false) {
            throw new NetworkException('cannot listen on ' . self::shown($uri) . ': ' . socket_strerror(socket_last_error()));
        }
        // SO_EXCLUSIVEADDRUSE is ~SO_REUSEADDR in Winsock; ext-sockets has no constant for it. Elsewhere (the tests
        // run this on Linux) a second bind is refused already.
        if ((PHP_OS_FAMILY === 'Windows' && !@socket_set_option($socket, SOL_SOCKET, ~SO_REUSEADDR, 1))
            || !@socket_bind($socket, $host, $port) || !@socket_listen($socket, $backlog)) {
            $problem = socket_strerror(socket_last_error($socket));
            socket_close($socket);

            throw new NetworkException('cannot listen on ' . self::shown($uri) . ': ' . $problem);
        }
        @socket_set_option($socket, SOL_TCP, TCP_NODELAY, 1);
        $resource = socket_export_stream($socket);
        if ($resource === false) {
            socket_close($socket);

            throw new NetworkException('cannot listen on ' . self::shown($uri) . ': the socket could not be made a stream');
        }
        stream_context_set_option($resource, 'socket', 'tcp_nodelay', true); // read by PHP on each accept

        return $resource;
    }

    public function resolve(string $name, float $timeout = 10.0, ?Cancellation $cancellation = null): array
    {
        if (!is_finite($timeout) || $timeout <= 0) {
            throw new NetworkException('a resolve timeout must be a positive number of seconds');
        }
        $shown = '"' . Text::truncate(addcslashes($name, "\0..\37\177\""), 200) . '"';
        $deadline = new TimeoutCancellation($timeout);
        try {
            $records = $this->resolver->resolve($name, null, new CompositeCancellation($deadline, $cancellation ?? new NullCancellation()));
        } catch (CancelledException|DnsException $error) {
            // Which cancellation fired tells the caller's from the timeout.
            $cancellation?->throwIfRequested();
            if ($deadline->isRequested()) {
                throw new NetworkException("cannot resolve {$shown}: no answer within {$timeout} s", 0, $error);
            }

            throw new NetworkException("cannot resolve {$shown}: " . $error->getMessage(), 0, $error);
        }
        return array_map(static fn(Record $record): string => $record->value, $records);
    }

    public function bindUdp(string $uri): UdpSocket
    {
        self::check($uri, ['udp']);
        $error = '';
        $resource = @stream_socket_server($uri, $code, $error, STREAM_SERVER_BIND);
        if ($resource === false) {
            throw new NetworkException('cannot bind ' . self::shown($uri) . ': ' . ($error !== '' ? $error : 'refused by the system'));
        }

        return new ResourceUdpSocket($resource);
    }

    /**
     * A connected stream resource: the name resolved first (without blocking), then each of its addresses tried in
     * turn until one answers.
     *
     * @return resource
     *
     * @throws NetworkException when no address answers
     * @throws CancelledException when the time is up or the caller cancelled
     */
    private function open(string $uri, float $timeout, Cancellation $until)
    {
        $targets = [$uri];
        if (str_starts_with($uri, 'tcp://')) {
            $parsed = Uri::parse($uri);
            $host = trim($parsed->getHost(), '[]');
            if (filter_var($host, FILTER_VALIDATE_IP) === false) {
                $targets = array_map(
                    static fn(string $ip): string => 'tcp://' . (str_contains($ip, ':') ? "[{$ip}]" : $ip) . ':' . $parsed->getPort(),
                    $this->resolve($host, $timeout, $until),
                );
            }
        }
        $failures = [];
        foreach ($targets as $target) {
            $context = stream_context_create(str_starts_with($target, 'tcp://') ? ['socket' => ['tcp_nodelay' => true]] : []);
            $error = '';
            $resource = @stream_socket_client($target, $code, $error, null, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT, $context);
            if ($resource === false) {
                $failures[] = $error !== '' ? $error : 'refused';

                continue;
            }
            Wait::writable($resource, $until); // the connection is made, or has failed
            if (@stream_socket_get_name($resource, true) !== false) {
                return $resource;
            }
            $failures[] = self::connectError($resource);
            fclose($resource);
        }

        throw new NetworkException('cannot connect to ' . self::shown($uri) . ': ' . implode('; ', array_unique($failures)));
    }

    /** @param resource $resource a socket whose connect failed */
    private static function connectError($resource): string
    {
        $socket = function_exists('socket_import_stream') ? @socket_import_stream($resource) : false;
        $code = $socket instanceof \Socket ? socket_get_option($socket, SOL_SOCKET, SO_ERROR) : false;

        return is_int($code) && $code !== 0 ? socket_strerror($code) : 'connection refused';
    }

    /** The context with the name to verify: its own, or else the host of a `tcp://` address (brackets of IPv6 off). */
    private static function named(ClientTlsContext $tls, string $uri): ClientTlsContext
    {
        if ($tls->getPeerName() !== '' || !str_starts_with($uri, 'tcp://')) {
            return $tls;
        }

        return $tls->withPeerName(trim(Uri::parse($uri)->getHost(), '[]'));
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
