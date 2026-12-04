<?php

declare(strict_types=1);

namespace Raphp\Http\Server;

/** Wraps a handler: it may change the request, answer itself, or change the response the handler gives. */
interface Middleware
{
    public function handleRequest(Request $request, RequestHandler $requestHandler): Response;
}
