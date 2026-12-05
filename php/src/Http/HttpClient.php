<?php

declare(strict_types=1);

namespace Raphp\Http;

use InvalidArgumentException;
use Raphp\Async\Cancellation;
use Raphp\Async\CancelledException;
use Raphp\Async\CompositeCancellation;
use Raphp\Async\NullCancellation;
use Raphp\Async\TimeoutCancellation;
use Raphp\Error\Text;
use Raphp\Http\Client\Internal\ConnectionPool;
use Raphp\Http\Client\Internal\NoResponse;
use Raphp\Http\Client\Request;
use Raphp\Http\Client\Response;
use Raphp\Http\Client\TimeoutException;
use Raphp\Network\Network;
use Raphp\Network\SocketNetwork;
use Raphp\Network\Tls;
use Raphp\Socket\ClientTlsContext;
use Raphp\Stream\BufferException;

/**
 * An HTTP client on Raphp's own code (plan P10.9; over amphp/http-client before, with the same names): it takes a
 * {@see Request} and gives a {@see Response} once its headers have arrived, the body read as it comes. What it adds:
 * the limits of {@see ClientLimits} on every request, a pool of kept-alive connections per host, one exception that
 * names the request, and no repeats of a request that may have reached the server.
 *
 * - An error status (4xx, 5xx) is a response like any other.
 * - Redirects 301, 302 and 303 are followed with a GET and no body (HEAD stays HEAD); 307 and 308 only for a GET or
 *   HEAD (any other method gets the redirect back). A redirect to another scheme, host or port does not carry the
 *   request's headers. More redirects than the limit: {@see HttpClientException}.
 * - A body over `responseBytes` fails while it is read (a `StreamException`, its previous a `ParseException`): it is
 *   never held whole, and the connection is closed.
 * - Cancelling a request ends it and closes its connection; the `CancelledException` is thrown as it is. A timeout is
 *   an {@see HttpClientException} whose previous is a {@see TimeoutException}.
 * - One connection is made per attempt, one attempt at the address. A request is sent a second time only when a
 *   kept-alive connection from the pool ended before any answer (the server had closed it), and then only if it is a
 *   GET, HEAD, OPTIONS, PUT or DELETE with a string body, or its sending failed.
 * - HTTPS verifies the server's certificate and name: against the system's authorities by default (F86), or against
 *   `$tls` (from {@see Tls::client()}, a private CA or a self-signed certificate). Over HTTPS, HTTP/2 is used when the
 *   server offers it (ALPN): one connection then carries many requests at once. Plain `http://` is HTTP/1.1.
 *
 * Its connections never reach a worker: the spawner marks every descriptor close-on-exec before starting one (D51).
 */
final class HttpClient
{
    private const array REPEATABLE = ['GET', 'HEAD', 'OPTIONS', 'PUT', 'DELETE'];

    /** The most of a redirect's own body that is read (and dropped) to keep its connection. */
    private const int REDIRECT_BODY_BYTES = 65_536;

    private readonly ConnectionPool $pool;

    public function __construct(
        private readonly ClientLimits $limits = new ClientLimits(),
        ?ClientTlsContext $tls = null,
        Network $network = new SocketNetwork(),
    ) {
        $this->pool = new ConnectionPool($limits->connectionsPerHost, $network, ($tls ?? Tls::client())->withApplicationLayerProtocols(['h2', 'http/1.1']));
    }

    /**
     * Sends a request and returns once its headers have arrived; the body is read from the response.
     *
     * @throws HttpClientException
     * @throws CancelledException when `$cancellation` comes first
     */
    public function request(Request $request, ?Cancellation $cancellation = null): Response
    {
        $cancellation ??= new NullCancellation();
        $until = new CompositeCancellation($cancellation, new TimeoutCancellation($this->limits->transferTimeout));
        $first = $request;
        $previous = null;
        try {
            for ($redirects = 0; ; ++$redirects) {
                $response = $this->send($request, $until)->withPrevious($previous);
                $next = $this->redirect($request, $response);
                if ($next === null) {
                    return $response;
                }
                if ($redirects >= $this->limits->redirects) {
                    $response->getBody()->close();

                    throw new HttpClientException(self::named($first) . "more than {$this->limits->redirects} redirects");
                }
                try {
                    $response->getBody()->buffer($until, self::REDIRECT_BODY_BYTES);
                } catch (BufferException) {
                    $response->getBody()->close(); // too long to read through: its connection is closed instead
                }
                $previous = $response;
                $request = $next;
            }
        } catch (CancelledException $cancelled) {
            $cancellation->throwIfRequested();

            throw new HttpClientException(self::named($first) . "no answer within the transfer timeout of {$this->limits->transferTimeout} s", 0, new TimeoutException('the transfer timeout passed', 0, $cancelled));
        } catch (HttpClientException $error) {
            throw $error;
        } catch (\Exception $error) {
            throw new HttpClientException(self::named($first) . $error->getMessage(), 0, $error);
        }
    }

    private function send(Request $request, Cancellation $until): Response
    {
        $connection = $this->pool->acquire($request->getUri(), $this->limits, $until);
        try {
            return $connection->send($request, $this->limits, $until);
        } catch (NoResponse $error) {
            $repeatable = in_array($request->getMethod(), self::REPEATABLE, true) && is_string($request->getBody());
            if (!$connection->reused || (!$repeatable && !($error->notSent && is_string($request->getBody())))) {
                throw $error;
            }
            // the server had closed the kept-alive connection: once more on a new one
            return $this->pool->acquire($request->getUri(), $this->limits, $until, fresh: true)->send($request, $this->limits, $until);
        }
    }

    /** The request a redirect leads to; null when it is not followed (handed back). */
    private function redirect(Request $request, Response $response): ?Request
    {
        $status = $response->getStatus();
        $location = $response->getHeader('location');
        if (!in_array($status, [301, 302, 303, 307, 308], true) || $location === null || $this->limits->redirects === 0) {
            return null;
        }
        $method = $request->getMethod();
        if (in_array($status, [307, 308], true) && !in_array($method, ['GET', 'HEAD'], true)) {
            return null;
        }
        try {
            $target = $request->getUri()->resolve($location);
        } catch (InvalidArgumentException) {
            return null; // not a URL: the caller gets the redirect
        }
        if (!in_array($target->getScheme(), ['http', 'https'], true)) {
            return null;
        }
        $origin = $request->getUri();
        $sameOrigin = $target->getScheme() === $origin->getScheme() && $target->getHost() === $origin->getHost() && $target->getPort() === $origin->getPort();
        $next = $sameOrigin ? clone $request : new Request($target, $method);
        $next->setUri($target);
        if ($status <= 303 && $method !== 'HEAD' && ($method !== 'GET' || $status === 303)) {
            // RFC 9110 15.4: the follow-up of a 301 or 302 after a POST, and of any 303, is a GET without the body
            $next->setMethod('GET');
            $next->setBody('');
            $next->removeHeader('content-type');
        }

        return $next;
    }

    private static function named(Request $request): string
    {
        return $request->getMethod() . ' "' . Text::truncate((string) $request->getUri(), 200) . '": ';
    }
}
