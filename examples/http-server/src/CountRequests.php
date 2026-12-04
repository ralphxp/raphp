<?php

declare(strict_types=1);

namespace Raphp\Examples\HttpServer;

use Raphp\Http\Server\Middleware;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\RequestHandler;
use Raphp\Http\Server\Response;

/** A middleware (Amp's own interface): counts the requests for the stats. */
final readonly class CountRequests implements Middleware
{
    public function __construct(private Stats $stats) {}

    public function handleRequest(Request $request, RequestHandler $requestHandler): Response
    {
        ++$this->stats->requests;

        return $requestHandler->handleRequest($request);
    }
}
