<?php

declare(strict_types=1);

namespace Raphp\Http\Server\Internal;

use Raphp\Http\Server\Middleware;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;

/** @internal */
final readonly class MiddlewareRequestHandler implements RequestHandler
{
    public function __construct(private Middleware $middleware, private RequestHandler $next) {}

    public function handleRequest(Request $request): Response
    {
        return $this->middleware->handleRequest($request, $this->next);
    }
}
