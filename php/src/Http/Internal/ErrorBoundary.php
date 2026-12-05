<?php

declare(strict_types=1);

namespace Raphp\Http\Internal;

use Psr\Log\LoggerInterface;
use Raphp\Http\HttpStatus;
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
 * @internal
 */
final readonly class ErrorBoundary implements Middleware
{
    public function __construct(private LoggerInterface $logger) {}

    public function handleRequest(Request $request, RequestHandler $requestHandler): Response
    {
        try {
            return $requestHandler->handleRequest($request);
        } catch (HttpErrorException $error) {
            return new Response($error->getStatus(), ['content-type' => 'text/plain; charset=utf-8'], ($error->getReason() ?? HttpStatus::getReason($error->getStatus())) . "\n");
        } catch (ClientException $error) {
            throw $error;
        } catch (Throwable $error) {
            $this->logger->error('an HTTP handler failed', ['method' => $request->getMethod(), 'path' => $request->getUri()->getPath(), 'exception' => $error]);

            return new Response(HttpStatus::INTERNAL_SERVER_ERROR, ['content-type' => 'text/plain; charset=utf-8'], "Internal server error\n");
        }
    }
}
