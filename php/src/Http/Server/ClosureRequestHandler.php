<?php

declare(strict_types=1);

namespace Raphp\Http\Server;

use Closure;

/** A closure as a request handler. */
final readonly class ClosureRequestHandler implements RequestHandler
{
    /** @param Closure(Request): Response $closure */
    public function __construct(private Closure $closure) {}

    public function handleRequest(Request $request): Response
    {
        return ($this->closure)($request);
    }
}
