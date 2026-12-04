<?php

declare(strict_types=1);

namespace Raphp\Http\Server;

/** Answers a request. */
interface RequestHandler
{
    public function handleRequest(Request $request): Response;
}
