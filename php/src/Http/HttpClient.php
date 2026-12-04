<?php

declare(strict_types=1);

namespace Raphp\Http;

use Amp\Http\Client\Connection\ConnectionLimitingPool;
use Amp\Http\Client\Connection\DefaultConnectionFactory;
use Amp\Http\Client\HttpClient as AmpHttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\HttpException;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use Amp\Socket\ConnectContext;
use Amp\Socket\DnsSocketConnector;
use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Async\NullCancellation;
use Raphp\Error\Text;
use Raphp\Http\Internal\BoundedConnectionFactory;
use Raphp\Http\Internal\DropBodyOnRedirect;
use Raphp\Http\Internal\RetryUnprocessed;
use Raphp\Network\Dns;
use Raphp\Network\Tls;
use Raphp\Socket\ClientTlsContext;
use Raphp\Socket\Internal\AmpTls;

/**
 * An HTTP client over amphp/http-client, Amp-native like the server (O13): it takes Amp's `Request` and gives Amp's
 * `Response`, whose body is a stream read as it arrives. What it adds: the limits of {@see ClientLimits} on every
 * request, a pool of kept-alive connections per host, one exception that names the request, and no repeats of a
 * failed request except one that never reached the server (see {@see RetryUnprocessed}), and at most 3 connections
 * made for one request (F79).
 *
 * - An error status (4xx, 5xx) is a response like any other.
 * - Redirects 301, 302 and 303 are followed with a GET and no body (Amp would keep the body: F80); 307 and 308 only
 *   for a GET (any other method gets the redirect back). A redirect to another host does not carry the request's headers. More redirects than the
 *   limit: {@see HttpClientException}.
 * - A body over `responseBytes` fails while it is read, with Amp's `StreamException` (its previous a `ParseException`):
 *   it is never held whole, and the connection is closed (measured: 72 KiB held and 128 KiB sent of 16 MiB, at 64 KiB).
 * - Cancelling a request ends it and gives its connection up; Amp's `CancelledException` is thrown as it is.
 *
 * - HTTPS verifies the server's certificate and name: against the system's authorities by default (found where the
 *   distribution keeps them, F86), or against `$tls` (from {@see Tls::client()}, a private CA or a self-signed
 *   certificate).
 *
 * Its connections never reach a worker: the spawner marks every descriptor close-on-exec before starting one (D51).
 */
final class HttpClient
{
    private readonly AmpHttpClient $client;

    public function __construct(private readonly ClientLimits $limits = new ClientLimits(), ?ClientTlsContext $tls = null)
    {
        Dns::install();   // names resolved without ever blocking (F87)
        // One attempt per connection: Amp's default connector tries 3 times with pauses, so a refused connection would
        // be reported after about 6 s (F78). TCP_NODELAY for the reason of F77.
        // At most 3 connections per request: Amp's pool would otherwise reconnect without end to a server that closes
        // each connection at once (F79).
        $factory = new BoundedConnectionFactory(new DefaultConnectionFactory(new DnsSocketConnector(), (new ConnectContext())->withTcpNoDelay()->withTlsContext(AmpTls::client($tls ?? Tls::client()))));
        $this->client = (new HttpClientBuilder())
            ->usingPool(ConnectionLimitingPool::byAuthority($limits->connectionsPerHost, $factory))
            ->retry(0)
            ->intercept(new DropBodyOnRedirect())
            ->intercept(new RetryUnprocessed())
            ->followRedirects($limits->redirects)
            ->build();
    }

    /**
     * Sends a request and returns once its headers have arrived; the body is read from the response. The client's
     * limits replace the request's own.
     *
     * @throws HttpClientException
     * @throws CancelledException
     */
    public function request(Request $request, ?Cancellation $cancellation = null): Response
    {
        $request->setTcpConnectTimeout($this->limits->connectTimeout);
        $request->setTlsHandshakeTimeout($this->limits->connectTimeout);
        $request->setTransferTimeout($this->limits->transferTimeout);
        $request->setInactivityTimeout($this->limits->inactivityTimeout);
        $request->setHeaderSizeLimit($this->limits->headerBytes);
        $request->setBodySizeLimit($this->limits->responseBytes);
        $request->setAttribute(DropBodyOnRedirect::METHOD, $request->getMethod());
        try {
            return $this->client->request($request, $cancellation ?? new NullCancellation());
        } catch (HttpException $error) {
            throw new HttpClientException($request->getMethod() . ' "' . Text::truncate((string) $request->getUri(), 200) . '": ' . $error->getMessage(), 0, $error);
        }
    }
}
