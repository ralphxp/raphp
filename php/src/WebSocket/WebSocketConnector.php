<?php

declare(strict_types=1);

namespace Raphp\WebSocket;

use Amp\Http\Client\Connection\DefaultConnectionFactory;
use Amp\Http\Client\Connection\UnlimitedConnectionPool;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\HttpException;
use Amp\Socket\ConnectContext;
use Amp\Socket\DnsSocketConnector;
use Amp\Websocket\Client\Rfc6455ConnectionFactory;
use Amp\Websocket\Client\Rfc6455Connector;
use Amp\Websocket\Client\WebsocketConnection;
use Amp\Websocket\Client\WebsocketHandshake;
use InvalidArgumentException;
use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Error\Text;
use Raphp\Http\Internal\BoundedConnectionFactory;
use Raphp\Network\Dns;
use Raphp\Network\NetworkException;
use Raphp\Network\Tls;
use Raphp\Socket\ClientTlsContext;
use Raphp\Socket\Internal\AmpTls;
use Raphp\WebSocket\Internal\Parts;

/**
 * Opens WebSocket connections (`ws://`, `wss://`) over amphp/websocket-client, Amp-native: it returns Amp's
 * `WebsocketConnection`. What it adds over Amp's defaults: the {@see WebSocketLimits} (Amp's client sends no pings,
 * so it would never notice a server that is gone), one connect attempt within `connectTimeout`, no compression, and
 * one exception that names the URL.
 *
 * A connection that is not read from stops reading its socket (Amp hands messages over one at a time), so the server
 * is held up, not this process's memory.
 */
final readonly class WebSocketConnector
{
    private Rfc6455Connector $connector;

    /** @param ?ClientTlsContext $tls for `wss://`: the authorities trusted ({@see Tls::client()}); the system's by default */
    public function __construct(private WebSocketLimits $limits = new WebSocketLimits(), private float $connectTimeout = 10.0, ?ClientTlsContext $tls = null)
    {
        if (!is_finite($connectTimeout) || $connectTimeout <= 0) {
            throw new InvalidArgumentException('WebSocketConnector: connectTimeout must be a positive number of seconds');
        }
        Dns::install();   // names resolved without ever blocking (F87)
        $http = (new HttpClientBuilder())
            ->usingPool(new UnlimitedConnectionPool(new BoundedConnectionFactory(new DefaultConnectionFactory(new DnsSocketConnector(), (new ConnectContext())->withTcpNoDelay()->withTlsContext(AmpTls::client($tls ?? Tls::client()))))))
            ->retry(0)
            ->followRedirects(0)
            ->build();
        $this->connector = new Rfc6455Connector(
            new Rfc6455ConnectionFactory(
                heartbeatQueue: Parts::heartbeat($limits),
                rateLimit: Parts::rateLimit($limits),
                parserFactory: Parts::parser($limits),
                closePeriod: $limits->closeSeconds,
            ),
            $http,
            null,
        );
    }

    /**
     * @param array<non-empty-string, string> $headers sent with the handshake
     *
     * @throws NetworkException
     * @throws CancelledException
     */
    public function connect(string $url, array $headers = [], ?Cancellation $cancellation = null): WebsocketConnection
    {
        if (preg_match('#\Awss?://#', $url) !== 1) {
            throw new NetworkException(self::shown($url) . ' is not a WebSocket address: it starts with ws:// or wss://');
        }
        try {
            $handshake = (new WebsocketHandshake($url, $headers))
                ->withTcpConnectTimeout($this->connectTimeout)
                ->withTlsHandshakeTimeout($this->connectTimeout);

            return $this->connector->connect($handshake, $cancellation);
        } catch (HttpException $error) {
            throw new NetworkException('cannot open a WebSocket to ' . self::shown($url) . ': ' . $error->getMessage(), 0, $error);
        } catch (\League\Uri\Contracts\UriException $error) {
            throw new NetworkException(self::shown($url) . ' is not a WebSocket address: ' . $error->getMessage(), 0, $error);
        }
    }

    private static function shown(string $url): string
    {
        return '"' . Text::truncate(addcslashes($url, "\0..\37\177\""), 200) . '"';
    }
}
