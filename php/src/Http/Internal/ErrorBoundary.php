<?php

declare(strict_types=1);

namespace Raphp\Http\Internal;

use Psr\Log\LoggerInterface;
use Raphp\Http\ErrorPages;
use Raphp\Http\HttpStatus;
use Raphp\Http\RequestTracing;
use Raphp\Http\Router;
use Raphp\Http\Server\ClientException;
use Raphp\Http\Server\HttpErrorException;
use Raphp\Http\Server\Middleware;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;
use Throwable;

/**
 * The innermost layer around every handler: a handler that throws is logged and answered 500, and the server carries
 * on. An `HttpErrorException` keeps its status; a `ClientException` (the client broke the request, for example a
 * body over the limit) goes on to the server, which answers it.
 *
 * With {@see ErrorPages} (plan P11.4) the answers are the application's pages, HTML or JSON, the router's own 404 and
 * 405 too; the log line of a failure has the request's id and the trace. The server then puts a second boundary
 * outside the application's middleware, so that what a middleware throws gets a page as well.
 *
 * @internal
 */
final readonly class ErrorBoundary implements Middleware
{
    public function __construct(private LoggerInterface $logger, private ?ErrorPages $pages = null) {}

    public function handleRequest(Request $request, RequestHandler $requestHandler): Response
    {
        try {
            $response = $requestHandler->handleRequest($request);
        } catch (HttpErrorException $error) {
            if ($this->pages !== null) {
                return $this->pages->render($request, $error->getStatus(), $error->getReason(), null, self::requestId(), $error->getHeaders()); // meant: no details
            }

            return new Response($error->getStatus(), ['content-type' => 'text/plain; charset=utf-8', ...$error->getHeaders()], ($error->getReason() ?? HttpStatus::getReason($error->getStatus())) . "\n");
        } catch (ClientException $error) {
            throw $error;
        } catch (Throwable $error) {
            if ($this->pages === null) {
                $this->logger->error('an HTTP handler failed', ['method' => $request->getMethod(), 'path' => $request->getUri()->getPath(), 'exception' => $error]);

                return new Response(HttpStatus::INTERNAL_SERVER_ERROR, ['content-type' => 'text/plain; charset=utf-8'], "Internal server error\n");
            }
            $id = self::requestId();
            $this->logger->error('an HTTP handler failed', ['method' => $request->getMethod(), 'path' => $request->getUri()->getPath(), 'request_id' => $id, 'exception' => $error, 'trace' => $error->getTraceAsString()]);

            return $this->pages->render($request, HttpStatus::INTERNAL_SERVER_ERROR, null, $error, $id);
        }

        if ($this->pages !== null && $request->hasAttribute(Router::UNMATCHED) && $request->getAttribute(Router::UNMATCHED) === true) {
            $request->removeAttribute(Router::UNMATCHED); // answered here: an outer boundary leaves it
            $allow = $response->getHeader('allow');

            return $this->pages->render($request, $response->getStatus(), null, null, self::requestId(), $allow === null ? [] : ['allow' => $allow]);
        }

        return $response;
    }

    /** The request's trace id when it is traced ({@see RequestTracing}), or a new id for this answer and its log line. */
    private static function requestId(): string
    {
        return RequestTracing::id() ?? bin2hex(random_bytes(16));
    }
}
