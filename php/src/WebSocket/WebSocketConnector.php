<?php

declare(strict_types=1);

namespace Raphp\WebSocket;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Async\CompositeCancellation;
use Raphp\Async\NullCancellation;
use Raphp\Async\TimeoutCancellation;
use Raphp\Error\Text;
use Raphp\Http\Server\Internal\UpgradedSocket;
use Raphp\Network\Network;
use Raphp\Network\NetworkException;
use Raphp\Network\SocketNetwork;
use Raphp\Network\Tls;
use Raphp\Socket\ClientTlsContext;

/**
 * Opens WebSocket connections (`ws://`, `wss://`; plan P7.4, Raphp's own since P10.7): one connect attempt within
 * `connectTimeout` (the TLS handshake and the WebSocket handshake included), the {@see WebSocketLimits} (pings, so a
 * server that is gone is noticed; message and rate limits), no compression, and one exception that names the URL.
 *
 * A connection that is not read from stops reading its socket once a few messages wait, so the server is held up, not
 * this process's memory.
 */
final class WebSocketConnector
{
    private const string GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    /** The most a handshake answer's head may take. */
    private const int HEAD_BYTES = 16_384;

    private int $nextId = 0;

    private readonly ClientTlsContext $tls;

    public function __construct(
        private readonly WebSocketLimits $limits = new WebSocketLimits(),
        private readonly float $connectTimeout = 10.0,
        ?ClientTlsContext $tls = null,
        private readonly Network $network = new SocketNetwork(),
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        if (!is_finite($connectTimeout) || $connectTimeout <= 0) {
            throw new InvalidArgumentException('WebSocketConnector: connectTimeout must be a positive number of seconds');
        }
        $this->tls = $tls ?? Tls::client();
    }

    /**
     * @param array<string, string> $headers more headers for the handshake (`origin`, `authorization`)
     *
     * @throws NetworkException when the URL is not a WebSocket address, or the connection or its handshake fails
     * @throws CancelledException when the cancellation comes first
     */
    public function connect(string $url, array $headers = [], ?Cancellation $cancellation = null): WebSocketConnection
    {
        $parts = parse_url($url);
        if (preg_match('#\Awss?://#', $url) !== 1 || $parts === false || !isset($parts['host']) || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            throw new NetworkException(self::shown($url) . ' is not a WebSocket address: it starts with ws:// or wss:// and names a host');
        }
        $secure = ($parts['scheme'] ?? '') === 'wss';
        $host = $parts['host'];
        $port = $parts['port'] ?? ($secure ? 443 : 80);
        $target = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $hostHeader = $host . (($secure && $port === 443) || (!$secure && $port === 80) ? '' : ":{$port}");
        $deadline = new TimeoutCancellation($this->connectTimeout);
        $socket = null;
        $until = new CompositeCancellation($deadline, $cancellation ?? new NullCancellation());

        try {
            $socket = $this->network->connect("tcp://{$host}:{$port}", $this->connectTimeout, $until, $secure ? $this->tls->withPeerName(trim($host, '[]')) : null);
            $key = base64_encode(random_bytes(16));
            $request = "GET {$target} HTTP/1.1\r\nhost: {$hostHeader}\r\nupgrade: websocket\r\nconnection: Upgrade\r\nsec-websocket-key: {$key}\r\nsec-websocket-version: 13\r\n";
            foreach ($headers as $name => $value) {
                if (preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/', $name) !== 1 || strpbrk($value, "\r\n\0") !== false) {
                    $socket->close();

                    throw new NetworkException("the handshake header {$name} is not valid");
                }
                $request .= "{$name}: {$value}\r\n";
            }
            $socket->write($request . "\r\n");

            $answer = '';
            while (!str_contains($answer, "\r\n\r\n")) {
                $chunk = $socket->read($until);
                if ($chunk === null) {
                    throw new NetworkException('the server closed the connection before its handshake answer');
                }
                $answer .= $chunk;
                if (strlen($answer) > self::HEAD_BYTES) {
                    throw new NetworkException('the handshake answer is over ' . self::HEAD_BYTES . ' bytes');
                }
            }
            $end = (int) strpos($answer, "\r\n\r\n");
            $lines = explode("\r\n", substr($answer, 0, $end));
            $status = array_shift($lines);
            if (preg_match('#\AHTTP/1\.1 (\d{3})(?: (.*))?\z#', $status, $match) !== 1) {
                throw new NetworkException('the handshake answer is not HTTP/1.1');
            }
            $responseHeaders = [];
            foreach ($lines as $line) {
                $colon = strpos($line, ':');
                if ($colon !== false) {
                    $responseHeaders[strtolower(substr($line, 0, $colon))][] = trim(substr($line, $colon + 1));
                }
            }
            if ($match[1] !== '101') {
                $socket->close();

                throw new NetworkException("the server answered {$match[1]} " . Text::truncate($match[2] ?? '', 100) . ', not 101');
            }
            $tokens = static fn(string $name): array => array_map('trim', explode(',', strtolower($responseHeaders[$name][0] ?? '')));
            if (!in_array('websocket', $tokens('upgrade'), true) || !in_array('upgrade', $tokens('connection'), true)) {
                $socket->close();

                throw new NetworkException('the server switched to something other than WebSocket');
            }
            if (($responseHeaders['sec-websocket-accept'][0] ?? '') !== base64_encode(sha1($key . self::GUID, true))) {
                $socket->close();

                throw new NetworkException('the server\'s Sec-WebSocket-Accept does not answer the key sent');
            }
            if (isset($responseHeaders['sec-websocket-extensions'])) {
                $socket->close();

                throw new NetworkException('the server agreed to an extension that was not asked for');
            }
        } catch (CancelledException $cancelled) {
            $cancellation?->throwIfRequested();
            $socket?->close();

            throw new NetworkException('cannot open a WebSocket to ' . self::shown($url) . ": no handshake within {$this->connectTimeout} s", 0, $cancelled);
        } catch (NetworkException $error) {
            $socket?->close();
            if (str_starts_with($error->getMessage(), 'cannot open a WebSocket')) {
                throw $error;
            }

            throw new NetworkException('cannot open a WebSocket to ' . self::shown($url) . ': ' . $error->getMessage(), 0, $error);
        } catch (\Raphp\Stream\StreamException $error) {
            $socket->close(); // only reads and writes of the open socket throw this

            throw new NetworkException('cannot open a WebSocket to ' . self::shown($url) . ': ' . $error->getMessage(), 0, $error);
        }

        // bytes that came with the answer belong to the WebSocket (a server may write at once)
        return new WebSocketConnection(++$this->nextId, new UpgradedSocket($socket, substr($answer, $end + 4)), $this->limits, $this->logger, $responseHeaders);
    }

    private static function shown(string $url): string
    {
        return '"' . Text::truncate(addcslashes($url, "\0..\37\177\""), 200) . '"';
    }
}
