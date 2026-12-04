<?php

declare(strict_types=1);

namespace Raphp\Http\Server;

/** The handler wrapped in the middleware, the first one outermost. */
function stackMiddleware(RequestHandler $handler, Middleware ...$middleware): RequestHandler
{
    foreach (array_reverse($middleware) as $one) {
        $handler = new Internal\MiddlewareRequestHandler($one, $handler);
    }

    return $handler;
}
