<?php

declare(strict_types=1);

namespace Raphp\WebSocket\Internal;

use Amp\Http\HttpStatus;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\Websocket\Server\Rfc6455Acceptor;
use Amp\Websocket\Server\WebsocketAcceptor;

/**
 * Takes a handshake with no `Origin` header (a program, not a browser) or with one of the listed origins; refuses any
 * other with 403. A browser always sends `Origin`, so a web page from elsewhere cannot open a WebSocket to a local
 * Raphp server (cross-site WebSocket hijacking) unless its origin is listed.
 *
 * @internal
 */
final readonly class OriginAcceptor implements WebsocketAcceptor
{
    /** @param list<string> $origins */
    public function __construct(private array $origins, private WebsocketAcceptor $acceptor = new Rfc6455Acceptor()) {}

    public function handleHandshake(Request $request): Response
    {
        $origin = $request->getHeader('origin');
        if ($origin !== null && !in_array($origin, $this->origins, true)) {
            return new Response(HttpStatus::FORBIDDEN, ['content-type' => 'text/plain; charset=utf-8', 'connection' => 'close'], "Origin not allowed\n");
        }

        return $this->acceptor->handleHandshake($request);
    }
}
