<?php

declare(strict_types=1);

namespace Raphp\Network;

use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Socket\ClientTlsContext;
use Raphp\Socket\ServerSocket;
use Raphp\Socket\ServerTlsContext;
use Raphp\Socket\Socket;
use Raphp\Socket\UdpSocket;

/**
 * Network services (plan P7.1, FRAMEWORK 4.2 tier 2): stream connections and listeners over TCP and Unix sockets,
 * and UDP. The sockets are Raphp's (`Raphp\Socket`, plan P10.3b): readable and writable streams that suspend the calling
 * Fiber, never the loop.
 *
 * Addresses are URIs: `tcp://host:port`, `unix:///path/to.sock` and, for datagrams, `udp://host:port`. Host names are
 * resolved without blocking ({@see Dns}). TLS (P8.1): see {@see Tls} for the contexts.
 */
interface Network
{
    /**
     * Opens a stream connection; with `$tls`, a TLS one, handshake done, the peer verified. The name verified is the
     * host of a `tcp://` address unless the context names one (a `unix://` address needs the context to name it).
     *
     * @param float $timeout seconds to wait for the connection, including resolving the name and the TLS handshake
     *
     * @throws NetworkException when the address is not valid or the connection cannot be made in time, or the TLS
     *                          handshake fails (the peer not trusted, its name not matching)
     * @throws CancelledException when `$cancellation` is cancelled first
     */
    public function connect(string $uri, float $timeout = 10.0, ?Cancellation $cancellation = null, ?ClientTlsContext $tls = null): Socket;

    /**
     * Listens for stream connections. `tcp://127.0.0.1:0` takes a free port; the listener's address says which.
     * With `$tls`, each accepted socket is ready for TLS but not yet in it: call its `setupTls()` (with a timeout of
     * your choice) before reading.
     *
     * With `$reusePort` (TCP only), several listeners (in several processes) may share the address, and the system
     * spreads the connections between them (`SO_REUSEPORT`: Linux spreads; macOS takes the option but does not spread,
     * so share one inherited listener there, P10.5).
     *
     * @throws NetworkException when the address is not valid or cannot be listened on (in use, no permission)
     */
    public function listen(string $uri, int $backlog = 128, ?ServerTlsContext $tls = null, bool $reusePort = false): ServerSocket;

    /**
     * Resolves a host name to its addresses, IPv4 and IPv6, without blocking the loop ({@see Dns}): the hosts file
     * first, then the nameservers. An IP address is returned as it is.
     *
     * @param float $timeout seconds to wait for the answer
     *
     * @return non-empty-list<string>
     *
     * @throws NetworkException when the name is not valid, has no address, or no answer came in time
     * @throws CancelledException when `$cancellation` is cancelled first
     */
    public function resolve(string $name, float $timeout = 10.0, ?Cancellation $cancellation = null): array;

    /**
     * Binds a datagram socket. `udp://127.0.0.1:0` takes a free port.
     *
     * @throws NetworkException when the address is not valid or cannot be bound
     */
    public function bindUdp(string $uri): UdpSocket;
}
