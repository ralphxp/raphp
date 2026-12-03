<?php

declare(strict_types=1);

namespace Raphp\Examples\HttpServer;

use Amp\Http\Server\Middleware;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;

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
