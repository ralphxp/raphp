<?php

declare(strict_types=1);

namespace Raphp\Http\Internal;

use Amp\Http\HttpStatus;
use Amp\Http\Server\ClientException;
use Amp\Http\Server\HttpErrorException;
use Amp\Http\Server\Middleware;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The innermost layer around every handler: a handler that throws is logged and answered 500, and the server carries
 * on. An `HttpErrorException` keeps its status; a `ClientException` (the client broke the request, for example a
 * body over the limit) goes to Amp, which answers it.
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
